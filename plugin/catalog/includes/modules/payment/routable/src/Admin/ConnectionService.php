<?php

/**
 * Checks and saves the connection; lists what the pickers offer.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Admin;

use Routable\ZenCart\Api\AccountInfo;
use Routable\ZenCart\Api\ClientFactory;
use Routable\ZenCart\Api\NotConnectedException;
use Routable\ZenCart\Settings\Endpoint;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Support\Text;
use Routable\ZenCart\Vendor\Routable\Exception\ApiException;
use Routable\ZenCart\Vendor\Routable\Exception\RoutableException;
use Routable\ZenCart\Vendor\Routable\Exception\TransportException;

/**
 * Used by the connection page. The account's mode can change at Routable (Pro to Lite, say), so it's read again at most
 * once a day when an admin opens the plugin's pages ({@see self::checkDaily()}): Zen Cart has no scheduler of its own.
 */
final class ConnectionService
{
    /** A secret key: `sk_test_` or `sk_live_`, then letters and digits. */
    public const SECRET_KEY_PATTERN = '/^sk_(test|live)_[A-Za-z0-9]+$/D';

    /** A public key: `pk_test_` or `pk_live_`, then 32 letters and digits. */
    public const PUBLIC_KEY_PATTERN = '/^pk_(test|live)_[A-Za-z0-9]{32}$/D';

    public const DAY = 86400;

    /** Settings that belong to one account and environment: cleared when another is connected. */
    private const ACCOUNT_BOUND = [Settings::ROUTING_PROFILE, Settings::CHECKOUT_BRAND, Settings::WEBHOOK_ENDPOINT_ID, Settings::WEBHOOK_SECRET];

    public function __construct(
        private Settings $settings,
        private readonly ClientFactory $clients,
        private readonly Logger $logger,
    ) {
    }

    /**
     * The settings as this service last saved them.
     */
    public function settings(): Settings
    {
        return $this->settings;
    }

    /**
     * Normalises the endpoint, checks the keys' formats (same environment for both), calls `GET /v1/account` with
     * them, and saves endpoint, keys and the account's ID, name, mode and livemode. A Lite account is set to the
     * payment page. Another account clears what belonged to the old one. The public key may be left empty: the payment
     * page works without it; the card fields need it.
     *
     * @throws ConnectionException With a message for the admin; nothing is saved.
     */
    public function connect(string $endpoint, #[\SensitiveParameter] string $secretKey, string $publicKey, int $now): AccountInfo
    {
        try {
            $origin = Endpoint::normalise($endpoint);
        } catch (\InvalidArgumentException $e) {
            throw new ConnectionException($e->getMessage(), 'endpoint', $e);
        }

        $secretKey = trim($secretKey);
        $publicKey = trim($publicKey);
        if (1 !== preg_match(self::SECRET_KEY_PATTERN, $secretKey, $secretMatch)) {
            throw new ConnectionException(Text::get('ROUTABLE_ADMIN_SECRET_KEY_FORMAT', 'Enter a secret key that starts with sk_test_ or sk_live_.'), 'secret_key');
        }
        if ('' !== $publicKey) {
            if (1 !== preg_match(self::PUBLIC_KEY_PATTERN, $publicKey, $publicMatch)) {
                throw new ConnectionException(Text::get(
                    'ROUTABLE_ADMIN_PUBLIC_KEY_FORMAT',
                    'Enter the whole public key from Developers in your Routable dashboard: pk_test_ or pk_live_ followed by 32 letters and digits.'
                ), 'public_key');
            }
            if ($publicMatch[1] !== $secretMatch[1]) {
                throw new ConnectionException(Text::get('ROUTABLE_ADMIN_KEYS_MIXED', 'The secret key and the public key are from different environments.'), 'public_key');
            }
        }

        $info = $this->retrieve(fn (): AccountInfo => $this->clients->account($this->clients->clientFor($origin, $secretKey))->retrieve());
        if ($info->livemode !== ('live' === $secretMatch[1])) {
            throw new ConnectionException(Text::get('ROUTABLE_ADMIN_KEY_ENVIRONMENT', 'This key does not match the environment of the endpoint.'), 'secret_key');
        }

        $changes = [Settings::ENDPOINT => $origin, Settings::SECRET_KEY => $secretKey, Settings::PUBLIC_KEY => $publicKey] + $this->accountChanges($info, $now);
        $same = $this->settings->get(Settings::ACCOUNT_ID) === $info->id
            && $this->settings->endpoint() === $origin
            && $this->settings->yes(Settings::ACCOUNT_LIVEMODE) === $info->livemode;
        if (!$same) {
            foreach (self::ACCOUNT_BOUND as $name) {
                $changes[$name] = '';
            }
        }
        $this->settings = $this->settings->update($changes);

        return $info;
    }

    /**
     * Reads the account again with the saved connection and saves its name, mode and livemode.
     *
     * @throws ConnectionException With a message for the admin.
     */
    public function refresh(int $now): AccountInfo
    {
        $info = $this->retrieve(fn (): AccountInfo => $this->clients->account()->retrieve());
        $this->settings = $this->settings->update($this->accountChanges($info, $now));

        return $info;
    }

    /**
     * Refreshes the account when it was last read a day ago or more (or never, or the clock went back). A failed
     * check keeps what's saved and waits a day.
     */
    public function checkDaily(int $now): void
    {
        if (!$this->settings->isConnected()) {
            return;
        }
        $last = $this->settings->get(Settings::ACCOUNT_CHECKED_AT);
        if (ctype_digit($last) && (int) $last <= $now && $now - (int) $last < self::DAY) {
            return;
        }
        try {
            $this->refresh($now);
        } catch (ConnectionException $e) {
            $this->settings = $this->settings->update([Settings::ACCOUNT_CHECKED_AT => (string) $now]);
            $this->logger->warning('Daily account check failed; the saved mode is kept.', ['reason' => $e->getMessage()]);
        }
    }

    /**
     * Clears the keys, the account and the webhook endpoint's settings, and turns the module off (the endpoint is kept
     * to ease connecting again). The webhook endpoint itself is deleted by the caller first, while the key works.
     */
    public function disconnect(): void
    {
        $this->settings = $this->settings->update([
            Settings::STATUS => Settings::NO,
            Settings::SECRET_KEY => '',
            Settings::PUBLIC_KEY => '',
            Settings::ACCOUNT_ID => '',
            Settings::ACCOUNT_NAME => '',
            Settings::ACCOUNT_MODE => '',
            Settings::ACCOUNT_LIVEMODE => Settings::NO,
            Settings::ACCOUNT_CHECKED_AT => '',
            Settings::WEBHOOK_ENDPOINT_ID => '',
            Settings::WEBHOOK_SECRET => '',
        ]);
    }

    /**
     * Routing profiles for the picker: ID => name, '' => "Account default" first. Every page of the list.
     *
     * @return array<string, string>
     * @throws ConnectionException
     */
    public function routingProfiles(): array
    {
        return $this->picker(function (): iterable {
            foreach ($this->clients->client()->routingProfiles->list(['limit' => 100])->autoPaging() as $profile) {
                yield $profile->id => $profile->name;
            }
        });
    }

    /**
     * Checkout brands for the picker: ID => name, '' => "Account default" first. Every page of the list.
     *
     * @return array<string, string>
     * @throws ConnectionException
     */
    public function checkoutBrands(): array
    {
        return $this->picker(function (): iterable {
            foreach ($this->clients->client()->checkoutBrands->list(['limit' => 100])->autoPaging() as $brand) {
                yield $brand->id => $brand->name;
            }
        });
    }

    /**
     * @return array<string, string>
     */
    private function accountChanges(AccountInfo $info, int $now): array
    {
        $changes = [
            Settings::ACCOUNT_ID => $info->id,
            Settings::ACCOUNT_NAME => $info->name,
            Settings::ACCOUNT_MODE => $info->mode,
            Settings::ACCOUNT_LIVEMODE => $info->livemode ? Settings::YES : Settings::NO,
            Settings::ACCOUNT_CHECKED_AT => (string) $now,
        ];
        if (!$info->isPro()) {
            $changes[Settings::INTEGRATION] = 'redirect';
        }

        return $changes;
    }

    /**
     * Runs an account call, turning every failure into a message for the admin.
     *
     * @param callable(): AccountInfo $call
     * @throws ConnectionException
     */
    private function retrieve(callable $call): AccountInfo
    {
        try {
            return $call();
        } catch (NotConnectedException $e) {
            throw self::notConnected($e);
        } catch (TransportException $e) {
            throw new ConnectionException(Text::get('ROUTABLE_ADMIN_ENDPOINT_UNREACHABLE', 'The endpoint could not be reached. Check it and try again.'), 'endpoint', $e);
        } catch (ApiException $e) {
            throw match ($e->httpStatus) {
                401 => new ConnectionException(Text::get('ROUTABLE_ADMIN_KEY_NOT_ACCEPTED', 'This secret key was not accepted.'), 'secret_key', $e),
                403 => new ConnectionException(Text::get('ROUTABLE_ADMIN_KEY_NO_ACCOUNT', 'This secret key cannot read the account. Use a key with full access.'), 'secret_key', $e),
                404 => self::notTheApi($e),
                default => new ConnectionException(Text::get('ROUTABLE_ADMIN_CHECK_FAILED', 'Routable could not check the connection. Please try again.'), '', $e),
            };
        } catch (\UnexpectedValueException | \InvalidArgumentException $e) {
            throw self::notTheApi($e);
        }
    }

    /**
     * @param callable(): iterable<string, string> $items
     * @return array<string, string>
     * @throws ConnectionException
     */
    private function picker(callable $items): array
    {
        $choices = ['' => Text::get('ROUTABLE_ADMIN_ACCOUNT_DEFAULT', 'Account default')];
        try {
            foreach ($items() as $id => $name) {
                $choices[$id] = $name;
            }

            return $choices;
        } catch (NotConnectedException $e) {
            throw self::notConnected($e);
        } catch (RoutableException | \UnexpectedValueException $e) {
            throw new ConnectionException(Text::get('ROUTABLE_ADMIN_LIST_FAILED', 'Routable could not load the list. Please try again.'), '', $e);
        }
    }

    private static function notConnected(\Throwable $previous): ConnectionException
    {
        return new ConnectionException(Text::get('ROUTABLE_ADMIN_CONNECT_FIRST', 'Connect your Routable account first.'), '', $previous);
    }

    private static function notTheApi(\Throwable $previous): ConnectionException
    {
        return new ConnectionException(Text::get('ROUTABLE_ADMIN_NOT_THE_API', 'No Routable API answered at this endpoint.'), 'endpoint', $previous);
    }
}
