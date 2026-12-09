<?php

/**
 * A voucher the shopper pays later, read from their payment and kept on the order.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Settings\Method;
use Routable\ZenCart\Support\Money;
use Routable\ZenCart\Vendor\Routable\Resource\Payment;

/**
 * While a payment's `next_action` is `voucher` (Multibanco on Stripe), the shopper pays later, at a cash machine or in
 * their bank's app, with these details. Kept on the order ({@see OrderMeta::VOUCHER}) as JSON, and checked again
 * whenever it's read: a field that isn't what a voucher can hold makes it none, so nothing wrong is ever shown. The link
 * is kept only when it's our own go link (`https://{host}/go/{code}`): the gateway's own page never reaches the shopper
 * from here. None of it is secret: it only lets someone pay the merchant.
 */
final class Voucher
{
    private const REFERENCE = '/^[A-Za-z0-9][A-Za-z0-9 -]{0,63}$/';
    private const ENTITY = '/^[0-9]{1,16}$/';
    private const CURRENCY = '/^[A-Z]{3}$/';
    private const GO_PATH = '#^/go/[A-Za-z0-9_-]{32,128}$#';

    private function __construct(
        public readonly string $method,
        public readonly string $entity,
        public readonly string $reference,
        public readonly int $amount,
        public readonly string $currency,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly string $url,
    ) {
    }

    /**
     * The voucher a payment waits on; null when it waits on none, or one that can't be used.
     */
    public static function ofPayment(Payment $payment): ?self
    {
        $action = $payment->nextAction;
        if (null === $action || 'voucher' !== $action->type || null === $action->voucher) {
            return null;
        }
        $voucher = $action->voucher;

        return self::checked(
            $voucher->paymentMethod->value,
            (string) $voucher->entity,
            $voucher->reference,
            $voucher->amount,
            $voucher->currency,
            $voucher->expiresAt,
            (string) $voucher->url,
        );
    }

    /**
     * The voucher kept on an order; null for none, or a kept value that isn't one.
     */
    public static function ofOrder(Order $order): ?self
    {
        $kept = json_decode($order->meta(OrderMeta::VOUCHER), true);
        if (!is_array($kept) || array_is_list($kept) || !is_string($kept['expires_at'] ?? null) || '' === $kept['expires_at']) {
            return null;
        }
        try {
            $expiresAt = new \DateTimeImmutable($kept['expires_at']);
        } catch (\Exception) {
            return null;
        }

        return self::checked(
            is_string($kept['method'] ?? null) ? $kept['method'] : '',
            is_string($kept['entity'] ?? null) ? $kept['entity'] : '',
            is_string($kept['reference'] ?? null) ? $kept['reference'] : '',
            is_int($kept['amount'] ?? null) ? $kept['amount'] : 0,
            is_string($kept['currency'] ?? null) ? $kept['currency'] : '',
            $expiresAt,
            is_string($kept['url'] ?? null) ? $kept['url'] : '',
        );
    }

    /**
     * As kept on the order.
     */
    public function json(): string
    {
        return (string) json_encode([
            'method' => $this->method,
            'entity' => $this->entity,
            'reference' => $this->reference,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'expires_at' => $this->expiresAt->format(DATE_ATOM),
            'url' => $this->url,
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * The method's name, e.g. Multibanco.
     */
    public function methodName(): string
    {
        return Method::find($this->method)->name ?? $this->method;
    }

    /**
     * The amount as text, e.g. `49.99 EUR`.
     */
    public function amountText(): string
    {
        return Money::fromMinor($this->amount, $this->currency) . ' ' . $this->currency;
    }

    /**
     * When it can no longer be paid, as `Y-m-d H:i UTC`.
     */
    public function payBy(): string
    {
        return $this->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i') . ' UTC';
    }

    /**
     * Whether it can no longer be paid at a moment.
     */
    public function expired(\DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }

    private static function checked(string $method, string $entity, string $reference, int $amount, string $currency, \DateTimeImmutable $expiresAt, string $url): ?self
    {
        if (
            null === Method::find($method) || 1 !== preg_match(self::REFERENCE, $reference) || ('' !== $entity && 1 !== preg_match(self::ENTITY, $entity))
            || $amount <= 0 || 1 !== preg_match(self::CURRENCY, $currency)
        ) {
            return null;
        }

        return new self($method, $entity, $reference, $amount, $currency, $expiresAt, self::goLink($url) ? $url : '');
    }

    /**
     * Whether a URL is our own go link: https, a host, `/go/{code}` and nothing else.
     */
    private static function goLink(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || 'https' !== ($parts['scheme'] ?? '') || '' === ($parts['host'] ?? '')) {
            return false;
        }
        foreach (['user', 'pass', 'query', 'fragment'] as $part) {
            if (isset($parts[$part])) {
                return false;
            }
        }

        return 1 === preg_match(self::GO_PATH, $parts['path'] ?? '');
    }
}
