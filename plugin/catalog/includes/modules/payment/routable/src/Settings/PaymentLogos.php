<?php

/**
 * The logos beside the checkout's label.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Settings;

/**
 * None by default; the merchant ticks the ones to show, before or after the label. The files are in
 * `assets/logos`, and the page gets them inline, as data URIs, so no address of the plugin is shown.
 */
final class PaymentLogos
{
    public const POSITION_AFTER = 'after';
    public const POSITION_BEFORE = 'before';

    /** In display order. Brand names are never translated. */
    private const CHOICES = [
        'visa' => 'Visa',
        'mastercard' => 'Mastercard',
        'amex' => 'American Express',
        'discover' => 'Discover',
        'diners' => 'Diners Club',
        'jcb' => 'JCB',
        'unionpay' => 'UnionPay',
        'maestro' => 'Maestro',
        'apple-pay' => 'Apple Pay',
        'google-pay' => 'Google Pay',
        'amazon_pay' => 'Amazon Pay',
        'cashapp' => 'Cash App Pay',
        'kakao_pay' => 'Kakao Pay',
        'klarna' => 'Klarna',
        'afterpay' => 'Afterpay / Clearpay',
        'affirm' => 'Affirm',
        'ideal' => 'iDEAL | Wero',
        'bancontact' => 'Bancontact',
        'p24' => 'P24',
        'trustly' => 'Trustly',
        'multibanco' => 'Multibanco',
        'crypto' => 'Crypto',
    ];

    /** Logos of methods that aren't a choice above. */
    private const METHOD_ONLY = ['paypal' => 'PayPal', 'card' => 'Card'];

    private function __construct()
    {
    }

    /**
     * The logos a merchant can pick.
     *
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_keys(self::CHOICES);
    }

    /**
     * A logo's label (its image's alt text).
     */
    public static function label(string $id): string
    {
        return self::CHOICES[$id] ?? self::METHOD_ONLY[$id] ?? '';
    }

    /**
     * A logo's file.
     */
    public static function file(string $id): string
    {
        return dirname(__DIR__, 2) . '/assets/logos/' . basename($id) . '.svg';
    }

    /**
     * The picked logos, known ones only, in display order.
     *
     * @return list<string>
     */
    public static function chosen(Settings $settings): array
    {
        $picked = $settings->list(Settings::PAYMENT_LOGOS);

        return array_values(array_filter(self::ids(), static fn (string $id): bool => in_array($id, $picked, true)));
    }

    /**
     * An `<img>` of a logo, inline, or '' when its file is missing.
     *
     * @param string|null $alt Its alt text: null for its label, '' where its name is beside it.
     */
    public static function img(string $id, ?string $alt = null): string
    {
        $file = self::file($id);
        $svg = is_file($file) ? file_get_contents($file) : false;
        if (false === $svg || '' === self::label($id)) {
            return '';
        }

        return '<img src="data:image/svg+xml;base64,' . base64_encode($svg) . '" alt="' . htmlspecialchars($alt ?? self::label($id), ENT_QUOTES, 'UTF-8')
            . '" height="24" style="height:24px;width:auto;vertical-align:middle;margin:0 2px">';
    }
}
