<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Settings\CheckoutMethods;
use Routable\ZenCart\Settings\Method;
use Routable\ZenCart\Settings\PaymentLogos;
use Routable\ZenCart\Vendor\Routable\Enum\CardSource;
use Routable\ZenCart\Vendor\Routable\Enum\PayMethod;

/**
 * The payment method definitions: each method's name, logo, currencies and how long its customer has to pay.
 */
final class MethodTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';

    /** The payment page's logos, when this module sits in the monorepo beside it. */
    private const PAGE_SCRIPT = self::ROOT . '/../../_backend/_checkout_shared/shared.js';

    public function testEveryMethodInDisplayOrder(): void
    {
        $this->assertSame(
            ['card', 'paypal', 'klarna', 'afterpay', 'affirm', 'amazon_pay', 'cashapp', 'kakao_pay', 'ideal', 'bancontact', 'p24', 'trustly', 'multibanco', 'crypto'],
            array_keys(Method::all()),
        );
    }

    public function testEachIsKeyedByItsOwnId(): void
    {
        foreach (Method::all() as $id => $method) {
            $this->assertSame($id, $method->id);
            $this->assertSame($method, Method::find($id));
        }
    }

    public function testAnUnknownMethodIsNone(): void
    {
        $this->assertNull(Method::find('bitcoin'));
        $this->assertNull(Method::find(''));
        $this->assertNull(Method::find('MULTIBANCO'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'card' => ['card', 'Card'];
        yield 'paypal' => ['paypal', 'PayPal'];
        yield 'afterpay' => ['afterpay', 'Afterpay / Clearpay'];
        yield 'kakao_pay' => ['kakao_pay', 'Kakao Pay'];
        yield 'ideal' => ['ideal', 'iDEAL | Wero'];
        yield 'multibanco' => ['multibanco', 'Multibanco'];
        yield 'crypto' => ['crypto', 'Crypto'];
    }

    #[DataProvider('names')]
    public function testItsName(string $id, string $name): void
    {
        $this->assertSame($name, Method::find($id)?->name);
    }

    /** The payment's payment_method is sent only as an SDK PayMethod. */
    public function testEachIsAPayMethodOfTheSdk(): void
    {
        foreach (array_keys(Method::all()) as $id) {
            $pay = PayMethod::tryFrom($id);
            $this->assertNotNull($pay, $id);
            $this->assertNotSame(PayMethod::Unknown, $pay, $id);
        }
    }

    public function testEachBesidesCardIsACardSourceOfTheSdk(): void
    {
        foreach (array_keys(Method::all()) as $id) {
            if (CheckoutMethods::CARD !== $id) {
                $source = CardSource::tryFrom($id);
                $this->assertNotNull($source, $id);
                $this->assertNotSame(CardSource::Unknown, $source, $id);
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function accepts(): iterable
    {
        yield 'Multibanco in EUR' => ['multibanco', 'EUR', true];
        yield 'Multibanco in eur' => ['multibanco', 'eur', true];
        yield 'Multibanco in USD' => ['multibanco', 'USD', false];
        yield 'Multibanco in KRW' => ['multibanco', 'KRW', false];
        yield 'Multibanco in nothing' => ['multibanco', '', false];
        yield 'Kakao Pay in KRW' => ['kakao_pay', 'KRW', true];
        yield 'Kakao Pay in EUR' => ['kakao_pay', 'EUR', false];
        yield 'Kakao Pay in USD' => ['kakao_pay', 'USD', false];
        yield 'crypto in USD' => ['crypto', 'USD', true];
        yield 'PayPal in any' => ['paypal', 'JPY', true];
        yield 'card in any' => ['card', 'KRW', true];
    }

    #[DataProvider('accepts')]
    public function testWhetherItIsPaidInACurrency(string $id, string $currency, bool $want): void
    {
        $this->assertSame($want, Method::find($id)?->accepts($currency));
    }

    public function testOnlyKakaoPayAndMultibancoHaveCurrencyLimits(): void
    {
        foreach (Method::all() as $id => $method) {
            $want = ['kakao_pay' => ['KRW'], 'multibanco' => ['EUR']][$id] ?? [];
            $this->assertSame($want, $method->currencies, $id);
        }
    }

    public function testOnlyMultibancoIsPaidLaterForElevenDays(): void
    {
        foreach (Method::all() as $id => $method) {
            $later = 'multibanco' === $id;
            $this->assertSame($later, $method->paysLater(), $id);
            $this->assertSame($later ? 11 : 0, $method->paysWithinDays, $id);
        }
    }

    public function testEachBesidesCardHasItsLogoFile(): void
    {
        foreach (array_keys(Method::all()) as $id) {
            if (CheckoutMethods::CARD !== $id) {
                $this->assertFileExists(PaymentLogos::file($id), $id);
            }
        }
    }

    /** A method among the payment logos is named there as at checkout. */
    public function testAMethodAmongThePaymentLogosHasItsName(): void
    {
        $logos = array_values(array_intersect(PaymentLogos::ids(), array_keys(Method::all())));

        $this->assertSame(['amazon_pay', 'cashapp', 'kakao_pay', 'klarna', 'afterpay', 'affirm', 'ideal', 'bancontact', 'p24', 'trustly', 'multibanco', 'crypto'], $logos);
        foreach ($logos as $id) {
            $this->assertSame(Method::find($id)?->name, PaymentLogos::label($id), $id);
        }
    }

    /** Each logo is the payment page's own, so the shopper sees the same mark on both. */
    public function testEachLogoIsThePaymentPagesOwn(): void
    {
        if (!is_file(self::PAGE_SCRIPT)) {
            $this->markTestSkipped('The payment page is not beside this module.');
        }
        $page = (string) file_get_contents(self::PAGE_SCRIPT);
        foreach (array_keys(Method::all()) as $id) {
            if (CheckoutMethods::CARD === $id) {
                continue;
            }
            $this->assertSame(1, preg_match('/^\s+' . preg_quote($id, '/') . ": '([^']+)',$/m", $page, $match), $id . ' has no logo on the page');
            $want = '<svg xmlns="http://www.w3.org/2000/svg" width="38" height="24" viewBox="0 0 38 24">' . $match[1] . "</svg>\n";
            $this->assertSame($want, file_get_contents(PaymentLogos::file($id)), $id);
        }
    }
}
