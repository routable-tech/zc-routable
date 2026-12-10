<?php

/**
 * The account's webhook endpoint for this store.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Webhooks;

use Routable\ZenCart\Admin\ConnectionException;
use Routable\ZenCart\Api\ClientFactory;
use Routable\ZenCart\Api\NotConnectedException;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Support\Text;
use Routable\ZenCart\Vendor\Routable\Enum\WebhookEndpointStatus;
use Routable\ZenCart\Vendor\Routable\Exception\ApiException;
use Routable\ZenCart\Vendor\Routable\Exception\AuthenticationException;
use Routable\ZenCart\Vendor\Routable\Exception\InvalidRequestException;
use Routable\ZenCart\Vendor\Routable\Exception\NotFoundException;
use Routable\ZenCart\Vendor\Routable\Exception\PermissionException;
use Routable\ZenCart\Vendor\Routable\Exception\RoutableException;
use Routable\ZenCart\Vendor\Routable\Exception\TransportException;
use Routable\ZenCart\Vendor\Routable\Resource\WebhookEndpoint;
use Routable\ZenCart\Vendor\Routable\RoutableClient;

/**
 * One endpoint at the store's webhook address for {@see self::EVENTS}; its ID and signing secret are saved (the secret
 * comes back only on create and roll). {@see self::ensure()}:
 * - the saved endpoint, when the API still has it: kept; put right (address, events, on) when it drifted; rolled when
 *   its secret isn't saved;
 * - else one already at this address (from an earlier install): reused, its secret rolled;
 * - else a new one.
 * The address must be https (the API refuses others). Every failure is a {@see ConnectionException} with a short
 * message for the admin; the API's own text and the secret are never shown or logged.
 */
final class EndpointManager
{
    /** The events the plugin acts on. */
    public const EVENTS = [
        'payment.succeeded',
        'payment.failed',
        'payment.canceled',
        'payment.expired',
        'payment.requires_action',
        'payment.partially_paid',
        'payment.late_payment',
        'refund.succeeded',
        'refund.failed',
        'dispute.opened',
        'dispute.won',
        'dispute.lost',
    ];

    /** The endpoint's description in the dashboard. */
    private const DESCRIPTION = 'Zen Cart';

    /**
     * @param string $url The store's webhook address ({@see \Routable\ZenCart\Checkout\ZenUrls::webhook()}).
     */
    public function __construct(
        private Settings $settings,
        private readonly ClientFactory $clients,
        private readonly Logger $logger,
        private readonly string $url,
    ) {
    }

    public function url(): string
    {
        return $this->url;
    }

    /**
     * The settings as this manager last saved them.
     */
    public function settings(): Settings
    {
        return $this->settings;
    }

    /**
     * Makes sure the endpoint exists, is on and its secret is saved.
     *
     * @throws ConnectionException
     */
    public function ensure(): WebhookEndpoint
    {
        if (!str_starts_with($this->url, 'https://')) {
            throw new ConnectionException(Text::get(
                'ROUTABLE_ADMIN_WEBHOOK_HTTPS',
                "Webhooks need your store on https. Switch the store's address to https and try again."
            ));
        }
        $client = $this->client();

        try {
            $endpoint = $this->saved($client);
            if (null !== $endpoint && '' === $this->settings->get(Settings::WEBHOOK_SECRET)) {
                $endpoint = $this->roll($client, $endpoint);
            }
            $endpoint ??= $this->found($client);
            $endpoint ??= $this->create($client);

            return $this->putRight($client, $endpoint);
        } catch (RoutableException $e) {
            throw $this->failure('Webhook endpoint not set up.', $e);
        }
    }

    /**
     * Adds the events this version acts on to the saved endpoint, for a store set up by an earlier one. Changes nothing
     * else, and makes no endpoint: one the merchant deleted or turned off stays that way. A failure is only logged;
     * opening the connection page puts it right too.
     */
    public function addEvents(): void
    {
        try {
            $client = $this->clients->client();
            $endpoint = $this->saved($client);
            if (null === $endpoint || in_array('*', $endpoint->enabledEvents, true)) {
                return;
            }
            $missing = array_values(array_diff(self::EVENTS, $endpoint->enabledEvents));
            if ([] === $missing) {
                return;
            }
            $client->webhookEndpoints->update($endpoint->id, ['enabled_events' => array_merge(array_values($endpoint->enabledEvents), $missing)]);
            $this->logger->info('Webhook events added.', ['webhook_endpoint_id' => $endpoint->id]);
        } catch (NotConnectedException) {
            return;
        } catch (RoutableException $e) {
            $this->logger->warning('Webhook events not added.', ['error' => get_class($e)]);
        }
    }

    /**
     * The saved endpoint as the API has it now, or null when there's none (or it was deleted).
     *
     * @throws ConnectionException The API didn't answer.
     */
    public function status(): ?WebhookEndpoint
    {
        if ('' === $this->settings->get(Settings::WEBHOOK_ENDPOINT_ID)) {
            return null;
        }

        try {
            return $this->saved($this->clients->client());
        } catch (NotConnectedException) {
            return null;
        } catch (RoutableException $e) {
            throw $this->failure('Webhook endpoint not checked.', $e);
        }
    }

    /**
     * Deletes the saved endpoint (if the API still has it) and makes a new one.
     *
     * @throws ConnectionException
     */
    public function recreate(): WebhookEndpoint
    {
        $this->deleteSaved();
        $this->clear();

        return $this->ensure();
    }

    /**
     * The admin's Delete: deletes the saved endpoint and clears its settings. Refused, nothing changes, so the page
     * never says the webhook is gone while it still exists.
     *
     * @throws ConnectionException
     */
    public function remove(): void
    {
        $this->deleteSaved();
        $this->clear();
    }

    /**
     * Disconnecting: deletes the saved endpoint and always clears its settings, as the keys are going too. Missing at
     * the API is fine; a refusal is logged.
     */
    public function delete(): void
    {
        $id = $this->settings->get(Settings::WEBHOOK_ENDPOINT_ID);
        if ('' === $id && '' === $this->settings->get(Settings::WEBHOOK_SECRET)) {
            return;
        }
        if ('' !== $id) {
            try {
                $this->clients->client()->webhookEndpoints->delete($id);
                $this->logger->info('Webhook endpoint deleted.', ['webhook_endpoint_id' => $id]);
            } catch (NotConnectedException | NotFoundException) {
                // Nothing to delete at the API.
            } catch (RoutableException $e) {
                $this->logger->warning('Webhook endpoint not deleted at Routable; settings cleared.', self::errorContext($e, $id));
            }
        }
        $this->clear();
    }

    /**
     * The secret key or API address just changed: deletes the old connection's endpoint and clears its settings. An ID
     * still saved means the same account, so the new key deletes it (the old one may be revoked already); else only the
     * old key can reach it. Always clears, as {@see self::delete()} does.
     *
     * @return bool False when it may still exist at the API; a refusal is logged.
     */
    public function deleteOld(string $id, string $origin, #[\SensitiveParameter] string $key): bool
    {
        $deleted = true;
        try {
            $client = $id === $this->settings->get(Settings::WEBHOOK_ENDPOINT_ID) ? $this->clients->client() : $this->clients->clientFor($origin, $key);
            $client->webhookEndpoints->delete($id);
            $this->logger->info('Webhook endpoint deleted.', ['webhook_endpoint_id' => $id]);
        } catch (NotFoundException) {
            // Gone already.
        } catch (NotConnectedException) {
            $deleted = false;
        } catch (RoutableException $e) {
            $this->logger->warning('Old webhook endpoint not deleted at Routable; settings cleared.', self::errorContext($e, $id));
            $deleted = false;
        }
        $this->clear();

        return $deleted;
    }

    /**
     * @throws ConnectionException
     */
    private function deleteSaved(): void
    {
        $id = $this->settings->get(Settings::WEBHOOK_ENDPOINT_ID);
        if ('' === $id) {
            return;
        }
        try {
            $this->client()->webhookEndpoints->delete($id);
            $this->logger->info('Webhook endpoint deleted.', ['webhook_endpoint_id' => $id]);
        } catch (NotFoundException) {
            // Gone already.
        } catch (RoutableException $e) {
            throw $this->failure('Webhook endpoint not deleted.', $e);
        }
    }

    /**
     * The saved endpoint, or null when none is saved or the API no longer has it.
     *
     * @throws RoutableException
     */
    private function saved(RoutableClient $client): ?WebhookEndpoint
    {
        $id = $this->settings->get(Settings::WEBHOOK_ENDPOINT_ID);
        if ('' === $id) {
            return null;
        }

        try {
            return $client->webhookEndpoints->retrieve($id);
        } catch (NotFoundException) {
            $this->logger->info('Saved webhook endpoint no longer exists.', ['webhook_endpoint_id' => $id]);

            return null;
        }
    }

    /**
     * An endpoint already at this address, with a new secret saved.
     *
     * @throws RoutableException
     */
    private function found(RoutableClient $client): ?WebhookEndpoint
    {
        foreach ($client->webhookEndpoints->list()->autoPaging() as $endpoint) {
            if ($endpoint->url === $this->url) {
                return $this->roll($client, $endpoint);
            }
        }

        return null;
    }

    /**
     * @throws RoutableException
     */
    private function create(RoutableClient $client): WebhookEndpoint
    {
        $endpoint = $client->webhookEndpoints->create(['url' => $this->url, 'enabled_events' => self::EVENTS, 'description' => self::DESCRIPTION]);
        $this->save($endpoint);
        $this->logger->info('Webhook endpoint created.', ['webhook_endpoint_id' => $endpoint->id]);

        return $endpoint;
    }

    /**
     * @throws RoutableException
     */
    private function roll(RoutableClient $client, WebhookEndpoint $endpoint): WebhookEndpoint
    {
        $rolled = $client->webhookEndpoints->rollSecret($endpoint->id);
        $this->save($rolled);
        $this->logger->info('Webhook endpoint secret rolled.', ['webhook_endpoint_id' => $rolled->id]);

        return $rolled;
    }

    /**
     * Updates an endpoint that's off, at another address or short of events. The secret stays the same.
     *
     * @throws RoutableException
     */
    private function putRight(RoutableClient $client, WebhookEndpoint $endpoint): WebhookEndpoint
    {
        $allEvents = in_array('*', $endpoint->enabledEvents, true) || [] === array_diff(self::EVENTS, $endpoint->enabledEvents);
        if ($endpoint->url === $this->url && $allEvents && WebhookEndpointStatus::Enabled === $endpoint->status) {
            return $endpoint;
        }
        $updated = $client->webhookEndpoints->update($endpoint->id, [
            'url' => $this->url,
            'enabled_events' => self::EVENTS,
            'status' => WebhookEndpointStatus::Enabled->value,
        ]);
        $this->logger->info('Webhook endpoint updated.', ['webhook_endpoint_id' => $updated->id]);

        return $updated;
    }

    /**
     * Saves an endpoint's ID and secret (when the answer carries one).
     */
    private function save(WebhookEndpoint $endpoint): void
    {
        $changes = [Settings::WEBHOOK_ENDPOINT_ID => $endpoint->id];
        if (null !== $endpoint->secret && '' !== $endpoint->secret) {
            $changes[Settings::WEBHOOK_SECRET] = $endpoint->secret;
        }
        $this->settings = $this->settings->update($changes);
    }

    private function clear(): void
    {
        $this->settings = $this->settings->update([Settings::WEBHOOK_ENDPOINT_ID => '', Settings::WEBHOOK_SECRET => '']);
    }

    /**
     * @throws ConnectionException No saved connection.
     */
    private function client(): RoutableClient
    {
        try {
            return $this->clients->client();
        } catch (NotConnectedException $e) {
            throw new ConnectionException(Text::get('ROUTABLE_ADMIN_CONNECT_FIRST', 'Connect your Routable account first.'), '', $e);
        }
    }

    /**
     * Logs an API failure and turns it into a message for the admin.
     */
    private function failure(string $log, RoutableException $e): ConnectionException
    {
        $this->logger->warning($log, self::errorContext($e, $this->settings->get(Settings::WEBHOOK_ENDPOINT_ID)));

        $message = match (true) {
            $e instanceof TransportException => Text::get('ROUTABLE_ADMIN_UNREACHABLE', 'Could not reach Routable. Please try again.'),
            $e instanceof AuthenticationException => Text::get('ROUTABLE_ADMIN_KEY_REFUSED', 'The secret key was refused. Check it on the Connection page.'),
            $e instanceof PermissionException => Text::get('ROUTABLE_ADMIN_WEBHOOK_PERMISSION', "The secret key can't manage webhooks. Use a key with full access."),
            $e instanceof InvalidRequestException && 'url' === $e->param => Text::get(
                'ROUTABLE_ADMIN_WEBHOOK_URL_REFUSED',
                "Routable refused this store's webhook address. It must be public and use https."
            ),
            $e instanceof InvalidRequestException => Text::get(
                'ROUTABLE_ADMIN_WEBHOOK_REFUSED',
                'Routable refused the webhook endpoint. Delete an unused endpoint in your Routable dashboard and try again.'
            ),
            default => Text::get('ROUTABLE_ADMIN_WEBHOOK_FAILED', 'Could not set up the webhook. Please try again.'),
        };

        return new ConnectionException($message, '', $e);
    }

    /**
     * @return array<string, mixed>
     */
    private static function errorContext(RoutableException $e, string $id): array
    {
        $context = '' === $id ? [] : ['webhook_endpoint_id' => $id];
        if ($e instanceof ApiException) {
            $context['http_status'] = $e->httpStatus;
            $context['code'] = (string) $e->errorCode;
            $context['request_id'] = (string) $e->requestId;
        } else {
            $context['error'] = get_class($e);
        }

        return $context;
    }
}
