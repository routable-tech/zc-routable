<?php

/**
 * What the shopper sees of the module at checkout.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Checkout;

use Routable\ZenCart\Settings\Appearance;
use Routable\ZenCart\Settings\CheckoutLanguage;
use Routable\ZenCart\Settings\CheckoutMethods;
use Routable\ZenCart\Settings\Endpoint;
use Routable\ZenCart\Settings\PaymentLogos;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\Text;

/**
 * - {@see self::title()}: the merchant's label, plain (Zen Cart saves it with the order and puts it in emails).
 * - {@see self::selection()}: Zen Cart's payment choice: the label with its logos, the description, and with "Choose
 *   methods" a radio for each ticked method, with its logo ({@see self::METHOD_FIELD}), that picks the module too.
 * - {@see self::confirmation()} / {@see self::processButton()}: on the confirmation page, the card fields and the
 *   hidden field their token goes in ({@see self::TOKEN_FIELD}), or the picked method's name.
 * - {@see self::cardFieldsHtml()}: the card fields' box, their options (`window.routableCheckout`: the public key,
 *   language, appearance, form and messages; never the secret key), the account's card fields script and ours.
 *
 * Nothing here names the gateway: shopper text is the merchant's or the language file's ({@see Text}); only code
 * names (ids, attributes, globals) say routable.
 */
final class CheckoutView
{
    public const METHOD_FIELD = 'routable_method';
    public const TOKEN_FIELD = 'routable_card_token';

    /**
     * @param string $language The shopper's Zen Cart language code.
     * @param string $assets   The module's assets folder.
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly string $language,
        private readonly string $assets,
    ) {
    }

    public function title(): string
    {
        $title = trim($this->settings->get(Settings::TITLE));

        return '' !== $title ? $title : Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_TITLE', 'Online Card Payment');
    }

    /**
     * The payment method the order shows, plain: the picked method's label, else the module's.
     */
    public function orderTitle(string $method): string
    {
        return '' === $method ? $this->title() : CheckoutMethods::shownAs($this->settings, $method);
    }

    /**
     * Zen Cart's `selection()` answer.
     *
     * @param string $picked   The method picked before, to tick again.
     * @param string $currency The order's currency: only methods paid in it are listed.
     * @return array{id: string, module: string, text?: string, fields?: list<array{title: string, field: string, tag: string}>}
     */
    public function selection(string $code, string $picked, string $currency): array
    {
        $title = self::e($this->title());
        $logos = implode('', array_map([PaymentLogos::class, 'img'], PaymentLogos::chosen($this->settings)));
        if ('' !== $logos) {
            $logos = '<span class="routable-logos">' . $logos . '</span>';
            $title = PaymentLogos::POSITION_BEFORE === $this->settings->get(Settings::LOGO_POSITION) ? $logos . ' ' . $title : $title . ' ' . $logos;
        }
        $selection = ['id' => $code, 'module' => $title];

        $description = trim($this->settings->get(Settings::DESCRIPTION));
        if ('' !== $description) {
            $selection['text'] = nl2br(self::e($description), false);
        }

        $fields = [];
        $offered = CheckoutMethods::offered($this->settings, $currency);
        $ticked = CheckoutMethods::preselected($offered, $picked);
        foreach ($offered as $id) {
            $tag = 'routable-method-' . $id;
            $fields[] = [
                'title' => PaymentLogos::img($id, '') . ' ' . self::e(CheckoutMethods::shownAs($this->settings, $id)),
                'field' => '<input type="radio" name="' . self::METHOD_FIELD . '" value="' . self::e($id) . '" id="' . self::e($tag) . '"'
                    . ($id === $ticked ? ' checked' : '')
                    . " onclick=\"var p=document.getElementById('pmt-" . self::e($code) . "');if(p){p.checked=true;}\">",
                'tag' => $tag,
            ];
        }
        if ([] !== $fields) {
            $selection['fields'] = $fields;
        }

        return $selection;
    }

    /**
     * The picked method: '' when there's none to pick (the payment page offers its own), null when one must be and the
     * post has none of the ticked ones paid in the order's currency.
     *
     * @param array<string, mixed> $post
     */
    public function method(array $post, string $currency): ?string
    {
        if ([] === CheckoutMethods::offered($this->settings, $currency)) {
            return '';
        }
        $method = $post[self::METHOD_FIELD] ?? null;

        return is_string($method) && CheckoutMethods::isOffered($this->settings, $method, $currency) ? $method : null;
    }

    /**
     * Whether this method is paid in the card fields.
     */
    public function hasCardFields(string $method): bool
    {
        return 'inline' === $this->settings->integration()
            && '' !== $this->settings->publicKey()
            && '' !== Endpoint::elementsScript($this->settings->endpoint())
            && CheckoutMethods::isCards($this->settings, $method);
    }

    /**
     * Whether a page where the shopper picks how to pay needs the card fields: card is offered and paid in them.
     */
    public function offersCardFields(): bool
    {
        return CheckoutMethods::choosing($this->settings)
            ? CheckoutMethods::isChosen($this->settings, CheckoutMethods::CARD) && $this->hasCardFields(CheckoutMethods::CARD)
            : $this->hasCardFields('');
    }

    /**
     * Zen Cart's `confirmation()` answer.
     *
     * @return array{title?: string, fields?: list<array{title: string, field: string}>}
     */
    public function confirmation(string $method): array
    {
        if ($this->hasCardFields($method)) {
            return ['title' => '', 'fields' => [['title' => '', 'field' => $this->cardFieldsHtml('#checkout_confirmation')]]];
        }
        if ('' !== $method) {
            return ['title' => self::e(CheckoutMethods::shownAs($this->settings, $method))];
        }

        return [];
    }

    /**
     * Zen Cart's `process_button()` answer: the hidden field the token goes in.
     */
    public function processButton(string $method): string
    {
        return $this->hasCardFields($method) ? self::tokenInput() : '';
    }

    public static function tokenInput(): string
    {
        return '<input type="hidden" name="' . self::TOKEN_FIELD . '" value="" data-routable-card-token>';
    }

    /**
     * The card fields, set up to fill the token field of the form and submit it.
     *
     * @param string $form The form's CSS selector.
     */
    public function cardFieldsHtml(string $form): string
    {
        $config = [
            'publicKey' => $this->settings->publicKey(),
            'locale' => CheckoutLanguage::forCustomer($this->settings, $this->language),
            'appearance' => (new Appearance($this->settings))->toArray(),
            'form' => $form,
            'i18n' => [
                'unavailable' => Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_CARD_UNAVAILABLE', 'The card form could not load. Please reload the page and try again.'),
                'failed' => Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_CARD_FAILED', 'Your card could not be checked. Please try again.'),
            ],
        ];

        return '<div class="routable-card-fields" data-routable-card-fields></div>'
            . '<p class="routable-card-error messageStackError" data-routable-card-error hidden></p>'
            . self::script('window.routableCheckout = ' . self::json($config) . ';')
            . '<script src="' . self::e(Endpoint::elementsScript($this->settings->endpoint())) . '"></script>'
            . self::script($this->asset('checkout.js'));
    }

    /**
     * The confirming page's checks: `window.routableConfirm` and its script.
     *
     * @param array<string, mixed> $config
     */
    public function confirmHtml(array $config): string
    {
        return self::script('window.routableConfirm = ' . self::json($config) . ';') . self::script($this->asset('confirm.js'));
    }

    /**
     * The pay page's busy Pay now button: `window.routablePay` and its script, after the form it watches.
     *
     * @param string $form The form's selector.
     */
    public function payHtml(string $form): string
    {
        return self::script('window.routablePay = ' . self::json(['form' => $form]) . ';') . self::script($this->asset('pay.js'));
    }

    /**
     * The order's page's own look ({@see OrderPageView}), in the theme's colours and fonts: '' when the file is missing.
     */
    public function styleHtml(): string
    {
        $css = $this->asset('order.css', 'css');

        return '' === $css || str_contains($css, '</') ? '' : '<style>' . $css . '</style>';
    }

    private function asset(string $name, string $folder = 'js'): string
    {
        $file = rtrim($this->assets, '/') . '/' . $folder . '/' . $name;
        $source = is_file($file) ? file_get_contents($file) : false;

        return false === $source ? '' : $source;
    }

    private static function script(string $source): string
    {
        return '' === $source ? '' : '<script>' . $source . '</script>';
    }

    /**
     * JSON safe inside a script tag.
     *
     * @param array<string, mixed> $value
     */
    private static function json(array $value): string
    {
        return (string) json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
