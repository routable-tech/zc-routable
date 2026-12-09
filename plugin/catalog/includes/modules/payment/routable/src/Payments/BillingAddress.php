<?php

/**
 * The payment's billing address.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

use Routable\ZenCart\Orders\Order;

/**
 * The order's billing address, sent only with a known country, and only the fields that are filled in.
 *
 * @phpstan-type Address array{line1?: string, line2?: string, city?: string, region?: string, postal_code?: string, country: string}
 */
final class BillingAddress
{
    /** API field => [Zen Cart's billing_* column, longest]. */
    private const FIELDS = [
        'line1' => ['street_address', 200],
        'line2' => ['suburb', 200],
        'city' => ['city', 100],
        'region' => ['state', 100],
        'postal_code' => ['postcode', 20],
    ];

    private function __construct()
    {
    }

    /**
     * The order's billing address, or null without a country.
     *
     * @return Address|null
     */
    public static function forOrder(Order $order): ?array
    {
        $country = $order->billingCountry();
        if (1 !== preg_match('/^[A-Z]{2}$/D', $country)) {
            return null;
        }
        $address = [];
        foreach (self::FIELDS as $field => [$column, $max]) {
            $value = $order->billing($column);
            if ('' !== $value) {
                $address[$field] = mb_substr($value, 0, $max);
            }
        }
        $address['country'] = $country;

        return $address;
    }

    /**
     * A saved address read back exactly as it was sent, or null.
     *
     * @return Address|null
     */
    public static function readBack(mixed $saved): ?array
    {
        if (!is_array($saved) || !is_string($saved['country'] ?? null) || 1 !== preg_match('/^[A-Z]{2}$/D', $saved['country'])) {
            return null;
        }
        $address = [];
        foreach (array_keys(self::FIELDS) as $field) {
            if (array_key_exists($field, $saved)) {
                if (!is_string($saved[$field]) || '' === $saved[$field]) {
                    return null;
                }
                $address[$field] = $saved[$field];
            }
        }
        if (count($saved) !== count($address) + 1) {
            return null;
        }
        $address['country'] = $saved['country'];

        return $address;
    }
}
