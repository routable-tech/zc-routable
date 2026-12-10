<?php

/**
 * The payment page's language.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Settings;

use Routable\ZenCart\Support\Text;

/**
 * Sent as the payment's `locale` and to the card fields. "Use the store's language" (the default) follows the
 * shopper's language in Zen Cart; one the payment page lacks, and Traditional Chinese, are English.
 */
final class CheckoutLanguage
{
    public const LANGUAGES = ['en', 'es', 'zh', 'pt', 'fr', 'he'];

    private const TRADITIONAL = ['zh_tw', 'zh_hk', 'zh_mo'];

    private function __construct()
    {
    }

    /**
     * The choices, for the module's option.
     *
     * @return array<string, string>
     */
    public static function choices(): array
    {
        return [
            '' => Text::get('MODULE_PAYMENT_ROUTABLE_LANGUAGE_STORE', "Use the store's language"),
            'en' => 'English',
            'es' => 'Español',
            'zh' => '中文（简体）',
            'pt' => 'Português',
            'fr' => 'Français',
            'he' => 'עברית',
        ];
    }

    /**
     * The language for this shopper.
     *
     * @param string $storeLanguage The shopper's Zen Cart language code (e.g. `es`, `pt_BR`).
     */
    public static function forCustomer(Settings $settings, string $storeLanguage): string
    {
        $chosen = $settings->get(Settings::CHECKOUT_LANGUAGE);

        return in_array($chosen, self::LANGUAGES, true) ? $chosen : self::ofLocale($storeLanguage);
    }

    /**
     * A locale's language: `pt_BR` is `pt`, `de` is `en`.
     */
    public static function ofLocale(string $locale): string
    {
        $locale = strtolower(str_replace('-', '_', trim($locale)));
        if (in_array(substr($locale, 0, 5), self::TRADITIONAL, true)) {
            return 'en';
        }
        $language = explode('_', $locale)[0];
        $language = $language === 'iw' ? 'he' : $language; // Hebrew's old code

        return in_array($language, self::LANGUAGES, true) ? $language : 'en';
    }
}
