<?php

/**
 * What an order page does.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Checkout;

/**
 * Not found, send the shopper on (with a message to show there), or show the page.
 */
final class PageResult
{
    public const NOT_FOUND = 'not_found';
    public const REDIRECT = 'redirect';
    public const SHOW = 'show';

    private function __construct(
        public readonly string $kind,
        public readonly string $url = '',
        public readonly string $message = '',
    ) {
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND);
    }

    public static function redirect(string $url, string $message = ''): self
    {
        return new self(self::REDIRECT, $url, $message);
    }

    public static function show(): self
    {
        return new self(self::SHOW);
    }
}
