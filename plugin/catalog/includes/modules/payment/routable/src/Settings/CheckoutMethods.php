<?php

/**
 * The payment methods the checkout offers.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Settings;

use Routable\ZenCart\Support\Text;

/**
 * "One option" (the default) shows a single choice, and the payment page offers what the account has. "Choose
 * methods" shows each ticked method under it, so the shopper picks one at checkout; it's sent as the payment's
 * `payment_method`. Each method is the SDK's PayMethod value, defined once in {@see Method}. Card is the card fields
 * when they're on. A method is offered only in a currency it's paid in ({@see self::offered()}).
 */
final class CheckoutMethods
{
    public const ONE = 'one';
    public const CHOOSE = 'choose';
    public const CARD = 'card';

    private function __construct()
    {
    }

    /**
     * Every method, in display order.
     *
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_keys(Method::all());
    }

    /**
     * A method's label.
     */
    public static function label(string $id): string
    {
        return self::CARD === $id ? Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_METHOD_CARD', 'Card') : (Method::find($id)->name ?? $id);
    }

    /**
     * Whether the checkout lists methods one by one.
     */
    public static function choosing(Settings $settings): bool
    {
        return self::CHOOSE === $settings->get(Settings::CHECKOUT_METHODS);
    }

    /**
     * The ticked methods while choosing, in display order; none otherwise.
     *
     * @return list<string>
     */
    public static function chosen(Settings $settings): array
    {
        if (!self::choosing($settings)) {
            return [];
        }
        $ticked = $settings->list(Settings::METHODS);

        return array_values(array_filter(self::ids(), static fn (string $id): bool => in_array($id, $ticked, true)));
    }

    /**
     * Whether a method is one the shopper may pick now.
     */
    public static function isChosen(Settings $settings, string $id): bool
    {
        return in_array($id, self::chosen($settings), true);
    }

    /**
     * The ticked methods the shopper may pick in a currency, in display order: those paid in it ({@see Method::accepts()}).
     *
     * @return list<string>
     */
    public static function offered(Settings $settings, string $currency): array
    {
        return array_values(array_filter(self::chosen($settings), static fn (string $id): bool => (bool) Method::find($id)?->accepts($currency)));
    }

    /**
     * Whether a method is one the shopper may pick now, in a currency.
     */
    public static function isOffered(Settings $settings, string $id, string $currency): bool
    {
        return in_array($id, self::offered($settings, $currency), true);
    }
}
