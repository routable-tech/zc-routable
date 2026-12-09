<?php

/**
 * Amounts in minor units.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Support;

/**
 * Turns a decimal amount into the API's minor units and back, by the currency's ISO 4217 decimals. Decimal strings
 * are read digit by digit (never through a float), and halves round up, as Zen Cart's own rounding does.
 */
final class Money
{
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    private const THREE_DECIMAL = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    private function __construct()
    {
    }

    /**
     * The currency's decimals.
     */
    public static function decimals(string $currency): int
    {
        $currency = strtoupper(trim($currency));
        if (in_array($currency, self::ZERO_DECIMAL, true)) {
            return 0;
        }

        return in_array($currency, self::THREE_DECIMAL, true) ? 3 : 2;
    }

    /**
     * An amount in minor units.
     *
     * @throws \InvalidArgumentException Not a decimal number.
     */
    public static function toMinor(float|int|string $amount, string $currency): int
    {
        if (is_float($amount)) {
            if (!is_finite($amount)) {
                throw new \InvalidArgumentException('The amount is not a finite number.');
            }
            $amount = sprintf('%.10F', $amount);
        }
        $amount = trim((string) $amount);
        if (1 !== preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/D', $amount, $parts) || '' === $parts[2] . ($parts[3] ?? '')) {
            throw new \InvalidArgumentException('The amount is not a decimal number.');
        }

        $decimals = self::decimals($currency);
        $fraction = $parts[3] ?? '';
        $kept = substr(str_pad($fraction, $decimals, '0'), 0, $decimals);
        $next = $fraction[$decimals] ?? '0';
        $minor = (int) ltrim(('' === $parts[2] ? '0' : $parts[2]) . $kept, '0');
        if ($next >= '5') {
            ++$minor;
        }

        return '-' === $parts[1] && 0 !== $minor ? -$minor : $minor;
    }

    /**
     * Minor units as a decimal string, e.g. 1234 EUR is `12.34`.
     */
    public static function fromMinor(int $minor, string $currency): string
    {
        $decimals = self::decimals($currency);
        $sign = $minor < 0 ? '-' : '';
        $digits = str_pad((string) abs($minor), $decimals + 1, '0', STR_PAD_LEFT);
        if (0 === $decimals) {
            return $sign . $digits;
        }

        return $sign . substr($digits, 0, -$decimals) . '.' . substr($digits, -$decimals);
    }
}
