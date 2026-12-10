<?php

/**
 * What the module knows about each payment method: one definition per method, used everywhere.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Settings;

/**
 * A payment method the shop can offer at checkout ({@see CheckoutMethods}). Adding a method is one entry in
 * {@see self::all()} and its logo file (`assets/logos/{id}.svg`, the payment page's own); the tests check both.
 *
 * - `id`: the API's `payment_method`, its tick and its logo.
 * - `name`: the brand's name at checkout, never translated.
 * - `currencies`: the only currencies it can be paid in (ISO 4217, upper case), when it has such a limit; empty for a
 *   method the gateways take in many currencies, where the API's answer decides. It isn't offered in any other.
 * - `paysWithinDays`: how long after the order its customer may still pay, for a method paid later (a voucher paid at
 *   a cash machine or in a bank's app); 0 for one paid at checkout. Zen Cart never cancels an unpaid order, so its
 *   order simply waits; the order's page shows the voucher meanwhile ({@see \Routable\ZenCart\Payments\Voucher}).
 */
final class Method
{
    /**
     * @param list<string> $currencies
     */
    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $currencies = [],
        public readonly int $paysWithinDays = 0,
    ) {
    }

    /**
     * Every method, by ID, in display order.
     *
     * @return array<string, self>
     */
    public static function all(): array
    {
        static $all = null;
        if (null === $all) {
            $all = [];
            foreach (self::definitions() as $method) {
                $all[$method->id] = $method;
            }
        }

        return $all;
    }

    /**
     * A method by ID; null for none.
     */
    public static function find(string $id): ?self
    {
        return self::all()[$id] ?? null;
    }

    /**
     * Whether it can be paid in a currency (any case).
     */
    public function accepts(string $currency): bool
    {
        return [] === $this->currencies || in_array(strtoupper(trim($currency)), $this->currencies, true);
    }

    /**
     * Whether its customer pays after checkout (a voucher), so its order waits for days.
     */
    public function paysLater(): bool
    {
        return $this->paysWithinDays > 0;
    }

    /**
     * The definitions, in display order, card last. Multibanco: Stripe's voucher can be paid for 7 days and a payment made at
     * the end can take 4 more to arrive; Airwallex's page lasts 7 days. So 11.
     *
     * @return list<self>
     */
    private static function definitions(): array
    {
        return [
            new self('paypal', 'PayPal'),
            new self('klarna', 'Klarna'),
            new self('afterpay', 'Afterpay / Clearpay'),
            new self('affirm', 'Affirm'),
            new self('amazon_pay', 'Amazon Pay'),
            new self('cashapp', 'Cash App Pay'),
            new self('kakao_pay', 'Kakao Pay', ['KRW']),
            new self('ideal', 'iDEAL | Wero'),
            new self('bancontact', 'Bancontact'),
            new self('p24', 'P24'),
            new self('trustly', 'Trustly'),
            new self('multibanco', 'Multibanco', ['EUR'], 11),
            new self('crypto', 'Crypto'),
            new self(CheckoutMethods::CARD, 'Card'),
        ];
    }
}
