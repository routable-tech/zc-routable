<?php

/**
 * The admin's Connection and webhook page.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Admin;

use Routable\ZenCart\Services;
use Routable\ZenCart\Settings\Endpoint;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\Text;
use Routable\ZenCart\Vendor\Routable\Resource\WebhookEndpoint;

/**
 * Opening it ({@see self::open()}) checks the account at most once a day ({@see ConnectionService::checkDaily()}) and
 * sets up the webhook when it's missing or drifted ({@see \Routable\ZenCart\Webhooks\EndpointManager::ensure()}): Zen
 * Cart has no scheduler, so this is when it happens.
 *
 * Its buttons ({@see self::handle()}, posted with Zen Cart's securityToken, checked before this runs):
 * - connect: endpoint, secret key, public key. An empty secret key while connected to the same endpoint checks the
 *   saved one again (to change only the public key); it's never sent to another endpoint. A new key or endpoint
 *   replaces the old one's webhook (deleted with the old key), then the webhook is set up.
 * - save: the routing profile and checkout brand, only ones the account has.
 * - webhook_recreate, webhook_delete.
 * - disconnect: the webhook is deleted first, while the key works, then the keys are cleared and the module turned off.
 *
 * Each answers messages for the admin: `[success|warning|error, text]`. The secret key and webhook secret are never in
 * what the page shows ({@see self::state()}): the key only as its start and last four.
 */
final class ConnectionPage
{
    private Services $services;

    private ?WebhookEndpoint $endpoint = null;

    /** @var array<string, string> What was typed, when connecting failed. */
    private array $form = [];

    public function __construct(Services $services, private readonly int $now)
    {
        $this->services = $services;
    }

    /**
     * @param array<string, mixed> $post
     * @return list<array{string, string}>
     */
    public function handle(string $action, array $post): array
    {
        return match ($action) {
            'connect' => $this->connect($post),
            'save' => $this->save($post),
            'webhook_recreate' => $this->webhook(fn (): WebhookEndpoint => $this->services->endpoints()->recreate(), Text::get('ROUTABLE_ADMIN_WEBHOOK_RECREATED', 'The webhook was set up again.')),
            'webhook_delete' => $this->webhook(function (): ?WebhookEndpoint {
                $this->services->endpoints()->remove();

                return null;
            }, Text::get('ROUTABLE_ADMIN_WEBHOOK_DELETED', 'The webhook was deleted.')),
            'disconnect' => $this->disconnect(),
            default => [],
        };
    }

    /**
     * The page as opened: the daily check and the webhook, then what to show.
     *
     * @return array{connected: bool, account: string, mode: string, live: bool, endpoint: string, secret_key: string, public_key: string, webhook: array{id: string, url: string, status: string}|null, routing_profile: string, checkout_brand: string, form: array<string, string>, messages: list<array{string, string}>}
     */
    public function open(): array
    {
        $messages = [];
        if ($this->services->settings()->isConnected()) {
            $this->services->connection()->checkDaily($this->now);
            $this->services = $this->services->reload();
            $messages = $this->ensureWebhook();
        }

        return $this->state($messages);
    }

    /**
     * What the page shows.
     *
     * @param list<array{string, string}> $messages
     * @return array{connected: bool, account: string, mode: string, live: bool, endpoint: string, secret_key: string, public_key: string, webhook: array{id: string, url: string, status: string}|null, routing_profile: string, checkout_brand: string, form: array<string, string>, messages: list<array{string, string}>}
     */
    public function state(array $messages = []): array
    {
        $settings = $this->services->settings();
        $endpoint = $this->endpoint;
        if (null === $endpoint && $settings->isConnected() && '' !== $settings->get(Settings::WEBHOOK_ENDPOINT_ID)) {
            try {
                $endpoint = $this->services->endpoints()->status();
            } catch (ConnectionException $e) {
                $messages[] = ['error', $e->getMessage()];
            }
        }
        $key = $settings->secretKey();

        return [
            'connected' => $settings->isConnected(),
            'account' => $settings->get(Settings::ACCOUNT_NAME),
            'mode' => $settings->get(Settings::ACCOUNT_MODE),
            'live' => $settings->yes(Settings::ACCOUNT_LIVEMODE),
            'endpoint' => $settings->endpoint(),
            'secret_key' => '' === $key ? '' : substr($key, 0, 8) . '…' . substr($key, -4),
            'public_key' => $settings->publicKey(),
            'webhook' => null === $endpoint ? null : ['id' => $endpoint->id, 'url' => $endpoint->url, 'status' => $endpoint->status->value],
            'routing_profile' => $settings->get(Settings::ROUTING_PROFILE),
            'checkout_brand' => $settings->get(Settings::CHECKOUT_BRAND),
            'form' => $this->form,
            'messages' => $messages,
        ];
    }

    /**
     * The routing profiles and checkout brands to pick from, '' => "Account default" first.
     *
     * @return array{array<string, string>, array<string, string>}
     * @throws ConnectionException
     */
    public function picks(): array
    {
        return [$this->services->connection()->routingProfiles(), $this->services->connection()->checkoutBrands()];
    }

    public function services(): Services
    {
        return $this->services;
    }

    /**
     * @param array<string, mixed> $post
     * @return list<array{string, string}>
     */
    private function connect(array $post): array
    {
        $endpoint = self::text($post, 'endpoint');
        $secret = self::text($post, 'secret_key');
        $public = self::text($post, 'public_key');
        $before = $this->services->settings();
        if ('' === $secret && $before->isConnected() && self::sameEndpoint($endpoint, $before->endpoint())) {
            $secret = $before->secretKey();
        }
        try {
            $info = $this->services->connection()->connect($endpoint, $secret, $public, $this->now);
        } catch (ConnectionException $e) {
            $this->form = ['endpoint' => $endpoint, 'public_key' => $public];

            return [['error', $e->getMessage()]];
        }
        $this->services = $this->services->reload();
        $messages = [['success', Text::format('ROUTABLE_ADMIN_CONNECTED', 'Connected to %s.', $info->name)]];

        $id = $before->get(Settings::WEBHOOK_ENDPOINT_ID);
        $now = $this->services->settings();
        if ('' !== $id && ($now->secretKey() !== $before->secretKey() || $now->endpoint() !== $before->endpoint())) {
            if (!$this->services->endpoints()->deleteOld($id, $before->endpoint(), $before->secretKey())) {
                $messages[] = ['warning', Text::get('ROUTABLE_ADMIN_OLD_WEBHOOK', 'The old webhook could not be deleted. Delete it in your Routable dashboard.')];
            }
            $this->services = $this->services->reload();
        }

        return array_merge($messages, $this->ensureWebhook());
    }

    /**
     * @param array<string, mixed> $post
     * @return list<array{string, string}>
     */
    private function save(array $post): array
    {
        $profile = self::text($post, 'routing_profile');
        $brand = self::text($post, 'checkout_brand');
        try {
            [$profiles, $brands] = $this->picks();
        } catch (ConnectionException $e) {
            return [['error', $e->getMessage()]];
        }
        if (!array_key_exists($profile, $profiles) || !array_key_exists($brand, $brands)) {
            return [['error', Text::get('ROUTABLE_ADMIN_PICK_UNKNOWN', 'Pick a routing profile and checkout brand from the lists.')]];
        }
        $this->services->settings()->update([Settings::ROUTING_PROFILE => $profile, Settings::CHECKOUT_BRAND => $brand]);
        $this->services = $this->services->reload();

        return [['success', Text::get('ROUTABLE_ADMIN_SAVED', 'Saved.')]];
    }

    /**
     * @param \Closure(): ?WebhookEndpoint $change
     * @return list<array{string, string}>
     */
    private function webhook(\Closure $change, string $done): array
    {
        try {
            $this->endpoint = $change();
        } catch (ConnectionException $e) {
            return [['error', $e->getMessage()]];
        }
        $this->services = $this->services->reload();

        return [['success', $done]];
    }

    /**
     * @return list<array{string, string}>
     */
    private function disconnect(): array
    {
        $this->services->endpoints()->delete();
        $this->services = $this->services->reload();
        $this->services->connection()->disconnect();
        $this->services = $this->services->reload();
        $this->endpoint = null;

        return [['success', Text::get('ROUTABLE_ADMIN_DISCONNECTED', 'Disconnected.')]];
    }

    /**
     * @return list<array{string, string}>
     */
    private function ensureWebhook(): array
    {
        if (!$this->services->settings()->isConnected()) {
            return [];
        }
        try {
            $this->endpoint = $this->services->endpoints()->ensure();
        } catch (ConnectionException $e) {
            return [['error', $e->getMessage()]];
        } finally {
            $this->services = $this->services->reload();
        }

        return [];
    }

    /**
     * @param array<string, mixed> $post
     */
    private static function text(array $post, string $name): string
    {
        return is_string($post[$name] ?? null) ? trim($post[$name]) : '';
    }

    private static function sameEndpoint(string $typed, string $saved): bool
    {
        try {
            return '' !== $saved && Endpoint::normalise($typed) === $saved;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }
}
