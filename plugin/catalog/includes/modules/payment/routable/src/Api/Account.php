<?php

/**
 * The account behind a secret key.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Api;

use Routable\ZenCart\Vendor\Routable\RoutableClient;

/**
 * `GET /v1/account`: its ID, name, mode and livemode. It never carries the public key.
 */
final class Account
{
    public function __construct(private readonly RoutableClient $client)
    {
    }

    /**
     * @throws \Routable\ZenCart\Vendor\Routable\Exception\RoutableException The API refused or didn't answer.
     * @throws \UnexpectedValueException                                        The answer isn't an account.
     */
    public function retrieve(): AccountInfo
    {
        $account = $this->client->account->retrieve();

        return AccountInfo::fromArray([
            'object' => 'account',
            'id' => $account->id,
            'name' => $account->name,
            'mode' => $account->mode->value,
            'livemode' => $account->livemode,
        ]);
    }

    /**
     * Never the client's key.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['base_url' => $this->client->baseUrl()];
    }
}
