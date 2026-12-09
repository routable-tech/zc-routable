<?php

/**
 * The order's lines, sent as the payment's items.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

use Routable\ZenCart\Support\Money;
use Routable\ZenCart\Support\Text;

/**
 * Zen Cart's breakdown (products, then each order total: shipping, fees, tax, discounts) is taken when the order is
 * placed, while the checkout's own objects say which totals are credits ({@see self::snapshot()}), and kept with the
 * order, so paying again sends the same lines. It's sent only when its lines add up exactly to the amount in the
 * shopper's currency: first with prices before tax and the tax rows as lines, else with tax in each price and no tax
 * rows (stores that show prices with tax). Otherwise no items: the payment never depends on them.
 */
final class Items
{
    public const MAX_LINES = 50;

    private const MAX_QUANTITY = 10000;
    private const MAX_NAME = 255;
    private const MAX_SKU = 100;
    private const VERSION = 1;

    /** Totals that are never lines: they sum the rest. */
    private const SUMS = ['ot_subtotal', 'ot_total'];

    /** Totals Zen Cart adds to the order. */
    private const CHARGES = ['ot_shipping', 'ot_loworderfee', 'ot_cod_fee', 'ot_tax'];

    /** Totals Zen Cart takes off, besides credit class modules. */
    private const DISCOUNTS = ['ot_group_pricing', 'ot_coupon', 'ot_gv'];

    private function __construct()
    {
    }

    /**
     * What's kept with the order: each product (its total before and after tax, store currency) and each order
     * total, signed; a total of a module nobody can sign is kept unsigned, so no items are sent.
     *
     * @param list<array<string, mixed>> $products Zen Cart's `$order->products`.
     * @param list<array<string, mixed>> $totals   Zen Cart's order totals (code, title, value).
     * @param list<string>               $credits  The codes of credit class order totals (discounts).
     * @return array{v: int, products: list<array{name: string, sku: string, qty: string, ex: string, in: string, once: bool}>, totals: list<array{name: string, value: string, tax: bool, signed: bool}>}
     */
    public static function snapshot(array $products, array $totals, array $credits): array
    {
        $lines = [];
        foreach ($products as $product) {
            $qty = self::number($product['qty'] ?? 0);
            $price = self::number($product['final_price'] ?? 0);
            $once = self::number($product['onetime_charges'] ?? 0);
            $tax = self::number($product['tax'] ?? 0);
            $ex = $price * $qty + $once;
            $lines[] = [
                'name' => self::text($product['name'] ?? ''),
                'sku' => self::text($product['model'] ?? ''),
                'qty' => self::decimal($qty),
                'ex' => self::decimal($ex),
                'in' => self::decimal($ex * (1 + $tax / 100)),
                'once' => 0.0 !== $once,
            ];
        }

        $rows = [];
        foreach ($totals as $total) {
            $code = (string) ($total['code'] ?? '');
            if ('' === $code || in_array($code, self::SUMS, true)) {
                continue;
            }
            $value = abs(self::number($total['value'] ?? 0));
            $credit = in_array($code, $credits, true) || in_array($code, self::DISCOUNTS, true);
            $rows[] = [
                'name' => rtrim(self::text($total['title'] ?? ''), ": \t"),
                'value' => self::decimal($credit ? -$value : $value),
                'tax' => 'ot_tax' === $code,
                'signed' => $credit || in_array($code, self::CHARGES, true),
            ];
        }

        return ['v' => self::VERSION, 'products' => $lines, 'totals' => $rows];
    }

    /**
     * The items for the amount, or none when they don't add up exactly.
     *
     * @param array<mixed> $snapshot {@see self::snapshot()}, as kept with the order.
     * @param float        $rate     The order's currency rate (store currency → shopper's).
     * @return list<array{name: string, sku?: string, quantity: int, unit_amount: int}>
     */
    public static function forOrder(array $snapshot, int $amount, string $currency, float $rate): array
    {
        if (!is_array($snapshot['products'] ?? null) || !is_array($snapshot['totals'] ?? null) || [] === $snapshot['products']) {
            return [];
        }
        foreach ($snapshot['totals'] as $total) {
            if (!is_array($total) || true !== ($total['signed'] ?? null)) {
                return [];
            }
        }
        try {
            foreach (['ex', 'in'] as $prices) {
                $items = self::lines($snapshot['products'], $snapshot['totals'], $prices, $currency, $rate);
                if ([] === $items || count($items) > self::MAX_LINES) {
                    continue;
                }
                $sum = 0;
                foreach ($items as $item) {
                    $sum += $item['quantity'] * $item['unit_amount'];
                }
                if ($sum === $amount) {
                    return $items;
                }
            }
        } catch (\InvalidArgumentException) {
            return [];
        }

        return [];
    }

    /**
     * @param array<mixed> $products
     * @param array<mixed> $totals
     * @return list<array{name: string, sku?: string, quantity: int, unit_amount: int}>
     */
    private static function lines(array $products, array $totals, string $prices, string $currency, float $rate): array
    {
        $items = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                throw new \InvalidArgumentException('Not a product.');
            }
            $total = Money::toMinor(self::number($product[$prices] ?? '') * $rate, $currency);
            $items[] = self::item((string) ($product['name'] ?? ''), (string) ($product['qty'] ?? '0'), $total, (string) ($product['sku'] ?? ''), true === ($product['once'] ?? false));
        }
        foreach ($totals as $row) {
            if ('in' === $prices && true === $row['tax']) {
                continue;
            }
            $total = Money::toMinor(self::number($row['value'] ?? '') * $rate, $currency);
            if (0 !== $total) {
                $items[] = self::item((string) ($row['name'] ?? ''), '1', $total);
            }
        }

        return $items;
    }

    /**
     * One line: a whole quantity that divides the total is quantity × unit; else one line of the total, its
     * quantity in the name.
     *
     * @return array{name: string, sku?: string, quantity: int, unit_amount: int}
     */
    private static function item(string $name, string $qty, int $total, string $sku = '', bool $once = false): array
    {
        $name = '' === $name ? Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_ITEM', 'Item') : $name;
        $whole = 1 === preg_match('/^\d+$/D', $qty) ? (int) $qty : 0;
        if ($once || $whole < 1 || $whole > self::MAX_QUANTITY || 0 !== $total % $whole) {
            if ('1' !== $qty) {
                $name = $name . ' × ' . $qty;
            }
            $quantity = 1;
            $unit = $total;
        } else {
            $quantity = $whole;
            $unit = intdiv($total, $whole);
        }

        $item = ['name' => mb_substr($name, 0, self::MAX_NAME)];
        if ('' !== trim($sku)) {
            $item['sku'] = mb_substr(trim($sku), 0, self::MAX_SKU);
        }
        $item['quantity'] = $quantity;
        $item['unit_amount'] = $unit;

        return $item;
    }

    private static function text(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';

        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * A number as a plain decimal string, no float noise, trailing zeros dropped.
     */
    private static function decimal(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');

        return '-0' === $text ? '0' : $text;
    }
}
