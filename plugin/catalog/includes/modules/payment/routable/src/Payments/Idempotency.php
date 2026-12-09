<?php

/**
 * Idempotency keys.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

/**
 * Keys always carry the store's install ID, so two stores on one account never share one.
 * - Card fields: `zc-{install_id}-{order_id}-{otok_…}`. A new token is a new request (the API puts its card on the
 *   order's declined payment when it can); a double submit of the same token replays the first answer. Sent again
 *   with another customer because the API refused the first: `…-{otok_…}-c{retry}`.
 * - Payment page: `zc-{install_id}-{order_id}-r{attempt}`. One payment per order: the same key while the total and
 *   currency are unchanged (a replay answers the same page); a change moves to the next attempt and the old payment
 *   is cancelled.
 * - Refunds: `zc-{install_id}-{order_id}-refund-{row}`, the row the refund was recorded under before it was sent.
 */
final class Idempotency
{
    public const PREFIX = 'zc';

    private function __construct()
    {
    }

    /**
     * A card fields payment's key.
     */
    public static function inlineKey(string $installId, int $orderId, string $token, int $retry = 0): string
    {
        return self::key($installId, $orderId, 0 === $retry ? $token : $token . '-c' . $retry);
    }

    /**
     * A payment page payment's key.
     *
     * @throws \LogicException Attempts start at 1.
     */
    public static function redirectKey(string $installId, int $orderId, int $attempt): string
    {
        if ($attempt < 1) {
            throw new \LogicException('Attempts start at 1.');
        }

        return self::key($installId, $orderId, 'r' . $attempt);
    }

    /**
     * A refund's key.
     */
    public static function refundKey(string $installId, int $orderId, int $row): string
    {
        return self::key($installId, $orderId, 'refund-' . $row);
    }

    /**
     * `amount:currency`, in minor units: what a payment was made for.
     */
    public static function fingerprint(int $amount, string $currency): string
    {
        return $amount . ':' . strtoupper($currency);
    }

    /**
     * `zc-{install_id}-{order_id}-{suffix}`.
     *
     * @throws \LogicException No install ID.
     */
    private static function key(string $installId, int $orderId, string $suffix): string
    {
        if ('' === $installId) {
            throw new \LogicException('The install ID is missing.');
        }

        return self::PREFIX . '-' . $installId . '-' . $orderId . '-' . $suffix;
    }
}
