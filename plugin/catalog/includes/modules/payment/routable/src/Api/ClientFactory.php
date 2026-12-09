<?php

/**
 * SDK clients.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Api;

use Routable\ZenCart\Settings\Endpoint;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\ApiLogger;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Vendor\Routable\Exception\InvalidArgumentException;
use Routable\ZenCart\Vendor\Routable\Http\HttpClient;
use Routable\ZenCart\Vendor\Routable\RoutableClient;

/**
 * Clients for the saved connection, or for one being checked. The SDK retries what's safe to retry and keeps one
 * Idempotency-Key across its retries.
 */
final class ClientFactory
{
    public const TIMEOUT = 60;
    public const MAX_RETRIES = 2;

    /** The admin's daily account check: one short try. */
    public const ONE_TRY_TIMEOUT = 10;

    /** One call at its slowest: every try timing out, plus the SDK's longest waits between them. */
    public const WORST_CASE_SECONDS = self::TIMEOUT * (self::MAX_RETRIES + 1) + 8 * self::MAX_RETRIES;

    public function __construct(private readonly Settings $settings, private readonly Logger $logger, private readonly ?HttpClient $http = null)
    {
    }

    /**
     * A client for the saved connection.
     *
     * @throws NotConnectedException No usable saved connection.
     */
    public function client(): RoutableClient
    {
        $this->checkConnected();
        try {
            return $this->clientFor($this->settings->endpoint(), $this->settings->secretKey());
        } catch (InvalidArgumentException $e) {
            throw new NotConnectedException('The saved connection is not usable.', 0, $e);
        }
    }

    /**
     * A client for an origin and key being checked.
     */
    public function clientFor(string $origin, #[\SensitiveParameter] string $secretKey): RoutableClient
    {
        return $this->build($origin, $secretKey, self::TIMEOUT, self::MAX_RETRIES);
    }

    /**
     * A client that tries once, briefly.
     *
     * @throws NotConnectedException No saved connection.
     */
    public function oneTryClient(): RoutableClient
    {
        $this->checkConnected();

        return $this->build($this->settings->endpoint(), $this->settings->secretKey(), self::ONE_TRY_TIMEOUT, 0);
    }

    /**
     * The saved connection's account.
     *
     * @throws NotConnectedException No saved connection.
     */
    public function account(?RoutableClient $client = null): Account
    {
        return new Account($client ?? $this->client());
    }

    private function build(string $origin, #[\SensitiveParameter] string $secretKey, int $timeout, int $retries): RoutableClient
    {
        $options = [
            'base_url' => Endpoint::apiBase($origin),
            'timeout' => $timeout,
            'max_retries' => $retries,
            'logger' => new ApiLogger($this->logger),
        ];
        if (null !== $this->http) {
            $options['http_client'] = $this->http;
        }

        return new RoutableClient($secretKey, $options);
    }

    /**
     * @throws NotConnectedException
     */
    private function checkConnected(): void
    {
        if (!$this->settings->isConnected()) {
            throw new NotConnectedException('No account is connected.');
        }
    }
}
