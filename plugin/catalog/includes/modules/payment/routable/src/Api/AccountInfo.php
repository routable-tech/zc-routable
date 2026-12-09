<?php

/**
 * The connected account.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Api;

/**
 * What `GET /v1/account` says about the account a secret key belongs to.
 */
final class AccountInfo
{
    public const MODES = ['pro', 'lite'];

    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $mode,
        public readonly bool $livemode,
    ) {
    }

    /**
     * Reads an account.
     *
     * @param array<string, mixed> $data The account's fields.
     * @throws \UnexpectedValueException Not an account.
     */
    public static function fromArray(array $data): self
    {
        if ('account' !== ($data['object'] ?? null)) {
            throw new \UnexpectedValueException('The answer is not an account.');
        }
        $id = $data['id'] ?? null;
        $name = $data['name'] ?? null;
        $mode = $data['mode'] ?? null;
        $live = $data['livemode'] ?? null;
        if (!is_string($id) || '' === $id) {
            throw new \UnexpectedValueException('The account has no id.');
        }
        if (!is_string($name)) {
            throw new \UnexpectedValueException('The account has no name.');
        }
        if (!is_string($mode) || !in_array($mode, self::MODES, true)) {
            throw new \UnexpectedValueException('The account has an unknown mode.');
        }
        if (!is_bool($live)) {
            throw new \UnexpectedValueException('The account has no livemode.');
        }

        return new self($id, $name, $mode, $live);
    }

    /**
     * Whether card fields are open to it.
     */
    public function isPro(): bool
    {
        return 'pro' === $this->mode;
    }
}
