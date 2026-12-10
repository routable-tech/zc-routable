<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Settings\Appearance;
use Routable\ZenCart\Settings\CheckoutLanguage;
use Routable\ZenCart\Settings\CheckoutMethods;
use Routable\ZenCart\Settings\PaymentLogos;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Vendor\Routable\Enum\PayMethod;

/**
 * The checkout's methods, language, card fields' appearance and logos.
 */
final class CheckoutTest extends TestCase
{
    /**
     * @param array<string, string> $values
     */
    private static function settings(array $values): Settings
    {
        return new Settings($values);
    }

    public function testTheMethodsInDisplayOrder(): void
    {
        $this->assertSame(
            ['card', 'paypal', 'klarna', 'afterpay', 'affirm', 'amazon_pay', 'cashapp', 'kakao_pay', 'ideal', 'bancontact', 'p24', 'trustly', 'multibanco', 'crypto'],
            CheckoutMethods::ids(),
        );
        $this->assertSame('Kakao Pay', CheckoutMethods::label('kakao_pay'));
        $this->assertSame('Multibanco', CheckoutMethods::label('multibanco'));
        $this->assertSame('Crypto', CheckoutMethods::label('crypto'));
        $this->assertSame('bitcoin', CheckoutMethods::label('bitcoin'), 'an unknown method keeps its ID');
        $this->assertSame('Afterpay / Clearpay', CheckoutMethods::label('afterpay'));
        $this->assertSame('Cash App Pay', CheckoutMethods::label('cashapp'));
        $this->assertSame('iDEAL | Wero', CheckoutMethods::label('ideal'));
        $this->assertSame('Card', CheckoutMethods::label('card'));
    }

    public function testEachMethodIsAPayMethodOfTheSdk(): void
    {
        foreach (CheckoutMethods::ids() as $id) {
            $method = PayMethod::tryFrom($id);
            $this->assertNotNull($method, $id);
            $this->assertNotSame(PayMethod::Unknown, $method, $id);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>}>
     */
    public static function chosen(): iterable
    {
        yield 'one option' => [['MODULE_PAYMENT_ROUTABLE_METHODS' => 'card, paypal'], []];
        yield 'nothing ticked' => [['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose'], []];
        yield 'in display order' => [['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'trustly, card'], ['card', 'trustly']];
        yield 'an unknown one is dropped' => [['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'bitcoin, klarna'], ['klarna']];
    }

    /**
     * @param array<string, string> $values
     * @param list<string>          $want
     */
    #[DataProvider('chosen')]
    public function testChosenMethods(array $values, array $want): void
    {
        $this->assertSame($want, CheckoutMethods::chosen(self::settings($values)));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function offered(): iterable
    {
        yield 'euros' => ['EUR', ['card', 'ideal', 'multibanco']];
        yield 'won' => ['KRW', ['card', 'kakao_pay', 'ideal']];
        yield 'dollars' => ['USD', ['card', 'ideal']];
    }

    /**
     * @param list<string> $want
     */
    #[DataProvider('offered')]
    public function testOfferedAreTheChosenOnesPaidInTheCurrency(string $currency, array $want): void
    {
        $settings = self::settings(['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'multibanco, ideal, kakao_pay, card']);

        $this->assertSame($want, CheckoutMethods::offered($settings, $currency));
        foreach (['card', 'ideal', 'kakao_pay', 'multibanco'] as $id) {
            $this->assertSame(in_array($id, $want, true), CheckoutMethods::isOffered($settings, $id, $currency), $id);
        }
    }

    public function testTheMethodsAreTheDefinitions(): void
    {
        $this->assertSame(array_keys(\Routable\ZenCart\Settings\Method::all()), CheckoutMethods::ids());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function locales(): iterable
    {
        yield 'english' => ['en', 'en'];
        yield 'spanish' => ['es', 'es'];
        yield 'brazil' => ['pt_BR', 'pt'];
        yield 'french canada' => ['fr-CA', 'fr'];
        yield 'simplified chinese' => ['zh_CN', 'zh'];
        yield 'traditional chinese is english' => ['zh_TW', 'en'];
        yield 'hong kong is english' => ['zh-HK', 'en'];
        yield 'one we lack' => ['de', 'en'];
        yield 'empty' => ['', 'en'];
    }

    #[DataProvider('locales')]
    public function testTheLanguageOfALocale(string $locale, string $want): void
    {
        $this->assertSame($want, CheckoutLanguage::ofLocale($locale));
    }

    public function testTheChosenLanguageWinsOverTheStores(): void
    {
        $this->assertSame('fr', CheckoutLanguage::forCustomer(self::settings(['MODULE_PAYMENT_ROUTABLE_CHECKOUT_LANGUAGE' => 'fr']), 'es'));
        $this->assertSame('es', CheckoutLanguage::forCustomer(self::settings([]), 'es'));
        $this->assertSame('en', CheckoutLanguage::forCustomer(self::settings(['MODULE_PAYMENT_ROUTABLE_CHECKOUT_LANGUAGE' => 'xx']), 'de'));
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, mixed>}>
     */
    public static function appearances(): iterable
    {
        yield 'auto, no colours' => [[], ['theme' => 'auto']];
        yield 'auto sends both' => [
            ['MODULE_PAYMENT_ROUTABLE_COLOR_PRIMARY' => '#112233', 'MODULE_PAYMENT_ROUTABLE_COLOR_PRIMARY_DARK' => '#ABC'],
            ['theme' => 'auto', 'light' => ['colorPrimary' => '#112233'], 'dark' => ['colorPrimary' => '#abc']],
        ];
        yield 'light sends only light' => [
            ['MODULE_PAYMENT_ROUTABLE_APPEARANCE_THEME' => 'light', 'MODULE_PAYMENT_ROUTABLE_COLOR_TEXT' => '#000000', 'MODULE_PAYMENT_ROUTABLE_COLOR_TEXT_DARK' => '#ffffff'],
            ['theme' => 'light', 'light' => ['colorText' => '#000000']],
        ];
        yield 'a bad colour is dropped' => [['MODULE_PAYMENT_ROUTABLE_COLOR_BORDER' => 'red'], ['theme' => 'auto']];
        yield 'a bad theme is auto' => [['MODULE_PAYMENT_ROUTABLE_APPEARANCE_THEME' => 'neon'], ['theme' => 'auto']];
    }

    /**
     * @param array<string, string> $values
     * @param array<string, mixed>  $want
     */
    #[DataProvider('appearances')]
    public function testTheCardFieldsAppearance(array $values, array $want): void
    {
        $this->assertSame($want, (new Appearance(self::settings($values)))->toArray());
    }

    public function testEachLogoHasItsFileAndALabel(): void
    {
        foreach (PaymentLogos::ids() as $id) {
            $this->assertFileExists(PaymentLogos::file($id), $id);
            $this->assertNotSame('', PaymentLogos::label($id), $id);
        }
        foreach (CheckoutMethods::ids() as $id) {
            if ('card' !== $id) {
                $this->assertFileExists(PaymentLogos::file($id), $id);
            }
        }
    }

    public function testTheChosenLogosAreKnownOnesInOrder(): void
    {
        $settings = self::settings(['MODULE_PAYMENT_ROUTABLE_PAYMENT_LOGOS' => 'mastercard, nope, visa']);

        $this->assertSame(['visa', 'mastercard'], PaymentLogos::chosen($settings));
    }
}
