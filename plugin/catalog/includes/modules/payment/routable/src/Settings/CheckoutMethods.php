<?php

/**
 * The payment methods the checkout offers.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Settings;

use Routable\ZenCart\Support\Text;

/**
 * "One option" (the default, and when none is ticked) shows a single choice, and the payment page offers what the
 * account has. "Choose methods" shows each ticked method under it, card last, with its logo and the shop's label for
 * it, so the shopper picks one at checkout; it's sent as the payment's `payment_method`. Each method is the SDK's PayMethod value, defined once in {@see Method}. Card is the card fields
 * when they're on. A method is offered only in a currency it's paid in ({@see self::offered()}).
 */
final class CheckoutMethods
{
    public const ONE = 'one';
    public const CHOOSE = 'choose';
    public const CARD = 'card';

    /** The longest label, in characters: it's also the order's payment method (128 in Zen Cart's orders table). */
    public const LABEL_MAX = 60;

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
     * A method's own name.
     */
    public static function label(string $id): string
    {
        return self::CARD === $id ? Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_METHOD_CARD', 'Card') : (Method::find($id)->name ?? $id);
    }

    /**
     * A method's label at checkout: the shop's, else its own name. Plain text.
     */
    public static function shownAs(Settings $settings, string $id): string
    {
        $label = null === Method::find($id) ? '' : trim($settings->get(Settings::methodLabel($id)));

        return '' === $label ? self::label($id) : mb_substr($label, 0, self::LABEL_MAX);
    }

    /**
     * Whether the checkout lists methods one by one: the shop chose to and ticked at least one.
     */
    public static function choosing(Settings $settings): bool
    {
        return self::CHOOSE === $settings->get(Settings::CHECKOUT_METHODS) && [] !== self::ticked($settings);
    }

    /**
     * The ticked methods while choosing, in display order; none otherwise.
     *
     * @return list<string>
     */
    public static function chosen(Settings $settings): array
    {
        return self::choosing($settings) ? self::ticked($settings) : [];
    }

    /**
     * @return list<string>
     */
    private static function ticked(Settings $settings): array
    {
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
     * Whether the checkout has a way to pay in a currency: the one option, or a method to pick.
     */
    public static function atCheckout(Settings $settings, string $currency): bool
    {
        return !self::choosing($settings) || [] !== self::offered($settings, $currency);
    }

    /**
     * Whether a pick is paid in the card fields when they're on: card, or no pick where methods aren't listed.
     */
    public static function isCards(Settings $settings, string $method): bool
    {
        return self::CARD === $method || ('' === $method && !self::choosing($settings));
    }

    /**
     * The method ticked already when the shopper arrives: the one picked before, else card, else the first.
     *
     * @param list<string> $offered The methods shown.
     */
    public static function preselected(array $offered, string $picked): string
    {
        foreach ([$picked, self::CARD] as $id) {
            if (in_array($id, $offered, true)) {
                return $id;
            }
        }

        return $offered[0] ?? '';
    }

    /**
     * Whether a method is one the shopper may pick now, in a currency.
     */
    public static function isOffered(Settings $settings, string $id, string $currency): bool
    {
        return in_array($id, self::offered($settings, $currency), true);
    }
}
