<?php

/**
 * The order's key, in the shopper's links to its pages.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Orders;

use Routable\ZenCart\Payments\OrderMeta;

/**
 * Zen Cart orders have no key of their own, and a guest has no account to sign in with, so the plugin gives each order
 * a random one when it's placed ({@see OrderMeta::ORDER_KEY}). Only a link carrying it opens the order's pages; a wrong
 * one looks the same as no order at all.
 */
final class OrderKey
{
    private function __construct()
    {
    }

    /**
     * The order's key, made now if it has none (saved with the order).
     */
    public static function issue(Order $order): string
    {
        $key = $order->meta(OrderMeta::ORDER_KEY);
        if (1 !== preg_match('/^[0-9a-f]{32}$/D', $key)) {
            $key = bin2hex(random_bytes(16));
            $order->setMeta(OrderMeta::ORDER_KEY, $key);
        }

        return $key;
    }

    /**
     * Whether a link's key is the order's.
     */
    public static function matches(Order $order, string $given): bool
    {
        $key = $order->meta(OrderMeta::ORDER_KEY);

        return '' !== $key && '' !== $given && hash_equals($key, $given);
    }
}
