<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Checkout;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\ZenCart\Checkout\CheckoutView;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Tests\TestCase;

/**
 * What the shopper sees of the module at checkout: its label, the methods to pick, the card fields.
 */
final class CheckoutViewTest extends TestCase
{
    private const ASSETS = __DIR__ . '/../../../../plugin/catalog/includes/modules/payment/routable/assets';

    /**
     * @param array<string, string> $changes
     */
    private function view(array $changes = [], string $language = 'en'): CheckoutView
    {
        return new CheckoutView($this->settings($changes), $language, self::ASSETS);
    }

    // The label.

    public function testTheLabelIsTheMerchantsOrANeutralDefault(): void
    {
        $this->assertSame('Pay by card', $this->view(['MODULE_PAYMENT_ROUTABLE_TITLE' => ' Pay by card '])->title());
        $this->assertSame('Online Card Payment', $this->view(['MODULE_PAYMENT_ROUTABLE_TITLE' => ' '])->title());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function positions(): iterable
    {
        yield 'after' => ['after', '/^Pay by card <span class="routable-logos">.*alt="Visa".*alt="Mastercard".*<\/span>$/s'];
        yield 'before' => ['before', '/^<span class="routable-logos">.*alt="Visa".*<\/span> Pay by card$/s'];
    }

    #[DataProvider('positions')]
    public function testLogosGoBeforeOrAfterTheLabel(string $position, string $pattern): void
    {
        $module = $this->view([
            'MODULE_PAYMENT_ROUTABLE_TITLE' => 'Pay by card',
            'MODULE_PAYMENT_ROUTABLE_PAYMENT_LOGOS' => 'mastercard, visa, --none--',
            'MODULE_PAYMENT_ROUTABLE_LOGO_POSITION' => $position,
        ])->selection('routable', '', 'EUR')['module'];

        $this->assertMatchesRegularExpression($pattern, $module);
    }

    public function testTheLabelAndDescriptionAreEscaped(): void
    {
        $selection = $this->view(['MODULE_PAYMENT_ROUTABLE_TITLE' => '<b>Card</b>', 'MODULE_PAYMENT_ROUTABLE_DESCRIPTION' => "Safe & <i>fast</i>\nNo fees"])->selection('routable', '', 'EUR');

        $this->assertSame('&lt;b&gt;Card&lt;/b&gt;', $selection['module']);
        $this->assertSame('Safe &amp; &lt;i&gt;fast&lt;/i&gt;<br>' . "\n" . 'No fees', $selection['text'] ?? null);
    }

    public function testNoDescriptionNoText(): void
    {
        $this->assertArrayNotHasKey('text', $this->view()->selection('routable', '', 'EUR'));
        $this->assertArrayNotHasKey('fields', $this->view()->selection('routable', '', 'EUR'), 'one option: nothing to pick');
    }

    // Methods.

    public function testChoosingListsTheTickedMethodsInOrderEachSelectingTheModule(): void
    {
        $fields = $this->view(['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'ideal, card, nope'])->selection('routable', 'ideal', 'EUR')['fields'] ?? [];

        $this->assertSame(['iDEAL | Wero', 'Card'], self::titles($fields));
        $this->assertSame(['routable-method-ideal', 'routable-method-card'], array_column($fields, 'tag'));
        $this->assertStringContainsString('name="routable_method" value="card" id="routable-method-card"', $fields[1]['field']);
        $this->assertStringContainsString('" checked', $fields[0]['field'], 'the one picked before');
        $this->assertStringNotContainsString('" checked', $fields[1]['field']);
        foreach ($fields as $field) {
            $this->assertStringContainsString('<img src="data:image/svg+xml;base64,', $field['title']);
            $this->assertStringContainsString(' alt=""', $field['title'], 'its name is beside it');
        }
        $this->assertStringContainsString("getElementById('pmt-routable')", $fields[1]['field']);
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, mixed>, ?string}>
     */
    public static function posts(): iterable
    {
        $choosing = ['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'card, ideal'];
        yield 'one option: none to pick' => [[], ['routable_method' => 'ideal'], ''];
        yield 'a ticked method' => [$choosing, ['routable_method' => 'ideal'], 'ideal'];
        yield 'card' => [$choosing, ['routable_method' => 'card'], 'card'];
        yield 'an unticked method' => [$choosing, ['routable_method' => 'paypal'], null];
        yield 'none' => [$choosing, [], null];
        yield 'not a string' => [$choosing, ['routable_method' => ['ideal']], null];
    }

    /**
     * @param array<string, string> $settings
     * @param array<string, mixed>  $post
     */
    #[DataProvider('posts')]
    public function testThePickedMethodIsOnlyATickedOne(array $settings, array $post, ?string $want): void
    {
        $this->assertSame($want, $this->view($settings)->method($post, 'EUR'));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function currencies(): iterable
    {
        yield 'euros: Multibanco, not Kakao Pay' => ['EUR', ['PayPal', 'Multibanco', 'Card']];
        yield 'won: Kakao Pay, not Multibanco' => ['KRW', ['PayPal', 'Kakao Pay', 'Card']];
        yield 'dollars: neither' => ['USD', ['PayPal', 'Card']];
        yield 'lower case' => ['eur', ['PayPal', 'Multibanco', 'Card']];
    }

    /**
     * @param list<string> $want
     */
    #[DataProvider('currencies')]
    public function testOnlyMethodsPaidInTheOrdersCurrencyAreListed(string $currency, array $want): void
    {
        $settings = ['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'card, paypal, kakao_pay, multibanco'];

        $this->assertSame($want, self::titles($this->view($settings)->selection('routable', '', $currency)['fields'] ?? []));
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function pickedInACurrency(): iterable
    {
        yield 'Multibanco in euros' => ['multibanco', 'EUR', 'multibanco'];
        yield 'Multibanco in dollars' => ['multibanco', 'USD', null];
        yield 'Kakao Pay in won' => ['kakao_pay', 'KRW', 'kakao_pay'];
        yield 'Kakao Pay in euros' => ['kakao_pay', 'EUR', null];
        yield 'card in won' => ['card', 'KRW', 'card'];
    }

    /**
     * A method posted for a currency it isn't paid in is refused, as one not ticked is.
     */
    #[DataProvider('pickedInACurrency')]
    public function testThePickedMethodMustBePaidInTheOrdersCurrency(string $method, string $currency, ?string $want): void
    {
        $settings = ['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'card, kakao_pay, multibanco'];

        $this->assertSame($want, $this->view($settings)->method(['routable_method' => $method], $currency));
    }

    private const CHOOSE = ['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose'];

    /**
     * @param list<array{title: string, field: string, tag: string}> $fields
     * @return list<string>
     */
    private static function titles(array $fields): array
    {
        return array_map(static fn (array $field): string => trim(strip_tags($field['title'])), $fields);
    }

    public function testAMethodShowsTheShopsLabelEscaped(): void
    {
        $view = $this->view(self::CHOOSE + ['MODULE_PAYMENT_ROUTABLE_METHODS' => 'paypal, card', 'MODULE_PAYMENT_ROUTABLE_METHOD_LABEL_PAYPAL' => 'Pay <b>fast</b>']);
        $fields = $view->selection('routable', '', 'EUR')['fields'] ?? [];

        $this->assertStringEndsWith(' Pay &lt;b&gt;fast&lt;/b&gt;', $fields[0]['title']);
        $this->assertSame(['title' => 'Pay &lt;b&gt;fast&lt;/b&gt;'], $view->confirmation('paypal'));
        $this->assertSame('Pay <b>fast</b>', $view->orderTitle('paypal'), 'plain: Zen Cart escapes it');
        $this->assertSame($view->title(), $view->orderTitle(''));
    }

    public function testExactlyOneMethodIsTickedAtFirst(): void
    {
        $fields = $this->view(self::CHOOSE + ['MODULE_PAYMENT_ROUTABLE_METHODS' => 'paypal, klarna, card'])->selection('routable', '', 'EUR')['fields'] ?? [];

        $this->assertSame([false, false, true], array_map(static fn (array $f): bool => str_contains($f['field'], '" checked'), $fields));
    }

    public function testNoneTickedIsOneOption(): void
    {
        $view = $this->view(self::CHOOSE + ['MODULE_PAYMENT_ROUTABLE_METHODS' => '--none--', 'MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline']);

        $this->assertArrayNotHasKey('fields', $view->selection('routable', '', 'EUR'));
        $this->assertSame('', $view->method([], 'EUR'));
        $this->assertTrue($view->hasCardFields(''));
        $this->assertTrue($view->offersCardFields());
    }

    /** An order's pay page still opens when no ticked method takes its currency: the payment page offers what it can. */
    public function testNoMethodInTheCurrencyGoesToThePaymentPage(): void
    {
        $view = $this->view(self::CHOOSE + ['MODULE_PAYMENT_ROUTABLE_METHODS' => 'multibanco', 'MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline']);

        $this->assertSame('', $view->method([], 'USD'));
        $this->assertFalse($view->hasCardFields(''), 'card is not one of its methods');
        $this->assertFalse($view->offersCardFields());
    }

    // Card fields.

    /**
     * @return iterable<string, array{array<string, string>, string, bool}>
     */
    public static function cardFields(): iterable
    {
        $inline = ['MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline'];
        yield 'inline, one option' => [$inline, '', true];
        yield 'inline, card picked' => [$inline, 'card', true];
        yield 'inline, a method picked' => [$inline, 'ideal', false];
        yield 'redirect' => [[], '', false];
        yield 'a Lite account' => [$inline + ['ROUTABLE_ACCOUNT_MODE' => 'lite'], '', false];
        yield 'no public key' => [$inline + ['ROUTABLE_PUBLIC_KEY' => ''], '', false];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('cardFields')]
    public function testCardFieldsShowOnlyInlineForCardsWithAPublicKey(array $settings, string $method, bool $want): void
    {
        $view = $this->view($settings);

        $this->assertSame($want, $view->hasCardFields($method));
        $this->assertSame($want, str_contains($view->processButton($method), 'name="routable_card_token"'));
        $this->assertSame($want, str_contains($view->confirmation($method)['fields'][0]['field'] ?? '', 'data-routable-card-fields'));
    }

    public function testTheCardFieldsLoadTheAccountsScriptWithTheirOptions(): void
    {
        $html = $this->view([
            'MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline',
            'MODULE_PAYMENT_ROUTABLE_APPEARANCE_THEME' => 'dark',
            'MODULE_PAYMENT_ROUTABLE_COLOR_PRIMARY_DARK' => '#112233',
        ], 'fr')->cardFieldsHtml('#checkout_confirmation');

        $this->assertStringContainsString('<script src="https://pay.example.com/elements/v1/elements.js"></script>', $html);
        $config = $this->config($html, 'routableCheckout');
        $this->assertSame('pk_test_' . str_repeat('a', 32), $config['publicKey']);
        $this->assertSame('fr', $config['locale']);
        $this->assertSame('#checkout_confirmation', $config['form']);
        $this->assertSame('dark', $config['appearance']['theme']);
        $this->assertSame(['colorPrimary' => '#112233'], $config['appearance']['dark']);
        $this->assertArrayNotHasKey('secretKey', $config);
        $this->assertStringNotContainsString('sk_test_', $html);
    }

    public function testThePagesConfigCannotBreakOutOfItsScript(): void
    {
        $html = $this->view(['MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline'])->cardFieldsHtml('</script><script>alert(1)</script>');

        $this->assertSame(0, substr_count($html, '<script>alert(1)'));
    }

    public function testTheConfirmationNamesAPickedMethod(): void
    {
        $view = $this->view(['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'ideal']);

        $this->assertSame(['title' => 'iDEAL | Wero'], $view->confirmation('ideal'));
        $this->assertSame([], $this->view()->confirmation(''), 'one option: nothing to add');
        $this->assertSame('', $this->view()->processButton(''));
    }

    // Stealth.

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function everything(): iterable
    {
        yield 'redirect, one option' => [[]];
        yield 'inline, every method and logo' => [[
            'MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline',
            'MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose',
            'MODULE_PAYMENT_ROUTABLE_METHODS' => 'card, paypal, klarna, afterpay, affirm, amazon_pay, cashapp, ideal, bancontact, p24, trustly',
            'MODULE_PAYMENT_ROUTABLE_PAYMENT_LOGOS' => 'visa, mastercard, amex, discover, diners, jcb, unionpay, maestro, apple-pay, google-pay, amazon_pay, cashapp, klarna, afterpay, affirm, ideal, bancontact, p24, trustly',
            'MODULE_PAYMENT_ROUTABLE_DESCRIPTION' => 'Pay securely.',
        ]];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('everything')]
    public function testNothingTheShopperCanReadSaysRoutable(array $settings): void
    {
        $view = $this->view($settings);
        $selection = $view->selection('routable', 'card', 'EUR');
        $confirmation = $view->confirmation('card');
        $shown = [$view->title(), $selection['module'], $selection['text'] ?? '', $confirmation['title'] ?? '', $view->processButton('card')];
        foreach (array_merge($selection['fields'] ?? [], $confirmation['fields'] ?? []) as $field) {
            $shown[] = $field['title'];
            $shown[] = $field['field'];
        }

        foreach ($shown as $html) {
            $this->assertStringNotContainsStringIgnoringCase('routable', self::visible((string) $html));
        }
        if ($view->hasCardFields('card')) {
            $config = $this->config($view->cardFieldsHtml('#f'), 'routableCheckout');
            $this->assertStringNotContainsStringIgnoringCase('routable', (string) json_encode($config['i18n'] ?? null));
        }
    }

    /**
     * Text a shopper can read: tags, attribute values and scripts out, alt and title text kept.
     */
    private static function visible(string $html): string
    {
        preg_match_all('/\b(?:alt|title|placeholder|aria-label)="([^"]*)"/i', $html, $attributes);
        $text = strip_tags((string) preg_replace('/<script\b.*?<\/script>/is', '', $html));

        return $text . ' ' . implode(' ', $attributes[1]);
    }

    /**
     * @return array<string, mixed>
     */
    private function config(string $html, string $global): array
    {
        $this->assertSame(1, preg_match('/window\.' . $global . ' = (\{.*?\});<\/script>/s', $html, $m), 'config script');
        $config = json_decode($m[1], true);
        $this->assertIsArray($config);

        return $config;
    }
}
