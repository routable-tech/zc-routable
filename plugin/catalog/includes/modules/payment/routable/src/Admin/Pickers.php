<?php

/**
 * The module's own pickers in Modules → Payment.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Admin;

use Routable\ZenCart\Settings\CheckoutLanguage;
use Routable\ZenCart\Settings\CheckoutMethods;
use Routable\ZenCart\Settings\PaymentLogos;
use Routable\ZenCart\Settings\Settings;

/**
 * Zen Cart's pickers show the saved value itself (`zen_cfg_select_option`) or read it as a number
 * (`zen_cfg_select_drop_down`), so the options whose values are codes use these instead, through the module's
 * `routable::pickOne()` and `routable::pickMany()`: each choice by its label, the same markup as Zen Cart's. Many
 * sends `--none--` when nothing is ticked, as Zen Cart's does; {@see Settings::list()} reads that as nothing.
 */
final class Pickers
{
    private function __construct()
    {
    }

    /**
     * An option's choices, value → label; null for an option picked some other way.
     *
     * @return array<string, string>|null
     */
    public static function choices(string $name): ?array
    {
        return match ($name) {
            Settings::INTEGRATION => ['redirect' => 'Redirect', 'inline' => 'Inline'],
            Settings::CHECKOUT_METHODS => [
                CheckoutMethods::ONE => 'Don\'t list methods: shoppers choose on the payment page',
                CheckoutMethods::CHOOSE => 'List the methods ticked below at checkout',
            ],
            Settings::METHODS => array_combine(CheckoutMethods::ids(), array_map([CheckoutMethods::class, 'label'], CheckoutMethods::ids())),
            Settings::PAYMENT_LOGOS => array_combine(PaymentLogos::ids(), array_map([PaymentLogos::class, 'label'], PaymentLogos::ids())),
            Settings::LOGO_POSITION => [PaymentLogos::POSITION_AFTER => 'After the title', PaymentLogos::POSITION_BEFORE => 'Before the title'],
            Settings::CHECKOUT_LANGUAGE => CheckoutLanguage::choices(),
            Settings::APPEARANCE_THEME => ['auto' => 'Auto', 'light' => 'Light', 'dark' => 'Dark'],
            default => null,
        };
    }

    /**
     * Radio buttons, the saved choice ticked.
     */
    public static function one(string $name, string $value, string $key): string
    {
        $html = '';
        foreach (self::choices($name) ?? [] as $id => $label) {
            $html .= '<div class="radio"><label><input type="radio" name="configuration[' . self::e($key) . ']" value="' . self::e((string) $id) . '"'
                . ((string) $id === $value ? ' checked' : '') . '> ' . self::e($label) . '</label></div>';
        }

        return $html;
    }

    /**
     * Tick boxes, the saved choices ticked.
     */
    public static function many(string $name, string $value, string $key): string
    {
        $choices = self::choices($name);
        if (null === $choices) {
            return '';
        }
        $saved = array_map('trim', explode(',', $value));
        $field = 'configuration[' . self::e($key) . '][]';
        $html = '';
        foreach ($choices as $id => $label) {
            $html .= '<div class="checkbox"><label><input type="checkbox" name="' . $field . '" value="' . self::e((string) $id) . '"'
                . (in_array((string) $id, $saved, true) ? ' checked' : '') . '> ' . self::e($label) . '</label></div>';
        }

        return $html . '<input type="hidden" name="' . $field . '" value="--none--">';
    }

    /**
     * The methods at checkout: a tick box, the logo and the name of each, and, once ticked, the box for its label. The
     * labels are options of their own ({@see Settings::methodLabel()}); Zen Cart saves them with the rest.
     *
     * @param string $value The ticked methods, as saved.
     * @param string $key   The ticked methods' configuration key.
     */
    public static function methods(Settings $settings, string $value, string $key): string
    {
        $saved = array_map('trim', explode(',', $value));
        $field = 'configuration[' . self::e($key) . '][]';
        $html = '<style>.routable-pick:not(:has(:checked)) .routable-pick-label{display:none}</style>';
        foreach (CheckoutMethods::ids() as $id) {
            $name = self::e(CheckoutMethods::label($id));
            $label = Settings::methodLabel($id);
            $html .= '<div class="checkbox routable-pick"><label><input type="checkbox" name="' . $field . '" value="' . self::e($id) . '"'
                . (in_array($id, $saved, true) ? ' checked' : '') . '> ' . PaymentLogos::img($id, '') . ' ' . $name . '</label>'
                . '<input type="text" class="form-control routable-pick-label" name="configuration[' . self::e(Settings::configKey($label)) . ']" value="' . self::e($settings->get($label))
                . '" placeholder="' . $name . '" maxlength="' . CheckoutMethods::LABEL_MAX . '" aria-label="' . $name . ': label at checkout"></div>';
        }

        return $html . '<input type="hidden" name="' . $field . '" value="--none--">';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
