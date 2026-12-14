<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Checkout;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\ZenCart\Checkout\CheckoutView;
use Routable\ZenCart\Checkout\OrderPage;
use Routable\ZenCart\Checkout\OrderPageView;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Orders\OrderKey;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\Voucher;
use Routable\ZenCart\Tests\Unit\Payments\VoucherTest;
use Routable\ZenCart\Vendor\Routable\Resource\Payment;
use Routable\ZenCart\Tests\TestCase;

/**
 * The order's page as the shopper sees it: confirming, paying again, thank you.
 */
final class OrderPageViewTest extends TestCase
{
    private const ASSETS = __DIR__ . '/../../../../plugin/catalog/includes/modules/payment/routable/assets';
    private const FORM = '<form name="routable_pay" id="routable_pay" action="https://shop.example/pay" method="post"><input type="hidden" name="securityToken" value="t">';
    private const HOME = 'https://shop.example/';

    /**
     * @param array<string, string> $settings
     */
    private function view(array $settings = [], string $now = '2026-12-10T10:00:00Z'): OrderPageView
    {
        return new OrderPageView(new CheckoutView($this->settings($settings), 'en', self::ASSETS), $this->urls, static fn (): \DateTimeImmutable => new \DateTimeImmutable($now));
    }

    /**
     * A keyed order waiting on a voucher.
     *
     * @param array<string, mixed>  $voucher
     * @param array<string, string> $meta
     */
    private function waiting(array $voucher = [], array $meta = []): Order
    {
        $order = $this->keyed();
        $kept = Voucher::ofPayment(Payment::fromArray(VoucherTest::waitingJson($voucher)));
        $this->assertNotNull($kept);
        $order->setMeta(OrderMeta::PAYMENT_ID, 'pay_1');
        $order->setMeta(OrderMeta::VOUCHER, $kept->json());
        foreach ($meta as $key => $value) {
            $order->setMeta($key, $value);
        }
        $order->save();

        return $this->fresh($order);
    }

    public function testConfirmingShowsTheVoucherFirst(): void
    {
        $html = $this->view()->confirming($this->waiting(), self::HOME);

        $this->assertStringContainsString('<h2>Pay with Multibanco</h2>', $html);
        $this->assertStringContainsString('<th scope="row">Entity</th><td>12345</td>', $html);
        $this->assertStringContainsString('<th scope="row">Reference</th><td>123 456 789</td>', $html);
        $this->assertStringContainsString('<th scope="row">Amount</th><td>49.99 EUR</td>', $html);
        $this->assertStringContainsString('<th scope="row">Pay by</th><td>2026-12-16 10:00 UTC</td>', $html);
        $this->assertStringContainsString('<a href="' . VoucherTest::GO_LINK . '" class="button" target="_blank" rel="noopener noreferrer">View voucher</a>', $html);
        $this->assertLessThan(strpos($html, 'data-routable-confirm'), strpos($html, 'class="routable-voucher"'), 'the details before the checks');
        $this->assertStringContainsString('data-routable-confirm', $html, 'it still follows the payment');
    }

    public function testAVoucherWithoutAnEntityOrLinkShowsTheRest(): void
    {
        $html = $this->view()->confirming($this->waiting(['entity' => null, 'url' => 'https://payments.stripe.com/voucher']), self::HOME);

        $this->assertStringContainsString('Pay with Multibanco', $html);
        $this->assertStringNotContainsString('Entity', $html);
        $this->assertStringNotContainsString('View voucher', $html);
        $this->assertStringNotContainsString('stripe.com', $html, 'never the gateway page');
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function voucherHidden(): iterable
    {
        yield 'paid' => [[OrderMeta::PAID_BY => 'pay_1'], '2026-12-10T10:00:00Z'];
        yield 'failed' => [[OrderMeta::FAILED => 'yes'], '2026-12-10T10:00:00Z'];
        yield 'expired' => [[], '2026-12-16T10:00:00Z'];
    }

    /**
     * @param array<string, string> $meta
     */
    #[DataProvider('voucherHidden')]
    public function testTheVoucherIsHiddenOnceItCantBePaid(array $meta, string $now): void
    {
        $html = $this->view([], $now)->confirming($this->waiting([], $meta), self::HOME);

        $this->assertStringNotContainsString('class="routable-voucher"', $html);
        $this->assertStringContainsString('data-routable-confirm', $html);
    }

    public function testNoVoucherNoDetails(): void
    {
        $this->assertStringNotContainsString('class="routable-voucher"', $this->view()->confirming($this->keyed(), self::HOME));
    }

    public function testTheVoucherSaysNothingOfTheGateway(): void
    {
        $html = $this->view()->confirming($this->waiting(['url' => 'https://go.shop-pay.example/go/' . str_repeat('x', 32)]), self::HOME);
        $text = strip_tags((string) preg_replace('/<(script|style)\b.*?<\/\1>/is', '', $html));

        $this->assertStringNotContainsStringIgnoringCase('routable', $text);
        $this->assertStringNotContainsStringIgnoringCase('stripe', $html);
    }

    private function keyed(): Order
    {
        $order = $this->order(['order_total' => '19.99', 'currency' => 'EUR']);
        OrderKey::issue($order);
        $order->save();

        return $this->fresh($order);
    }

    public function testConfirmingChecksTheOrdersStatus(): void
    {
        $order = $this->keyed();

        $html = $this->view()->confirming($order, self::HOME);

        $this->assertStringContainsString('data-routable-confirm', $html);
        $this->assertStringContainsString('<p class="routable-confirm__message" data-routable-confirm-message role="status" aria-live="polite">This takes a few seconds. Please keep this page open.</p>', $html);
        $this->assertMatchesRegularExpression('/<p class="routable-confirm__link" data-routable-confirm-link hidden><a href="https:\/\/shop.example\/" class="button">Continue shopping<\/a><\/p>/', $html);
        $this->assertSame(1, preg_match('/window\.routableConfirm = (\{.*?\});<\/script>/s', $html, $m));
        $config = json_decode($m[1], true);
        $this->assertSame($this->urls->statusUrl($order), $config['statusUrl']);
        $this->assertSame(OrderPage::POLL_INTERVAL, $config['interval']);
        $this->assertSame(OrderPage::TIMEOUT, $config['timeout']);
        $this->assertSame(['confirming', 'error', 'stillConfirming'], array_keys($config['i18n']));
        $this->assertStringContainsString('startConfirm', $html, 'the script is in the page');
    }

    public function testConfirmingShowsASpinnerBeforeItsMessage(): void
    {
        $html = $this->view()->confirming($this->keyed(), self::HOME);

        $spinner = strpos($html, '<span class="routable-confirm__spinner" aria-hidden="true"></span>');
        $this->assertNotFalse($spinner);
        $this->assertLessThan(strpos($html, 'data-routable-confirm-message'), $spinner);
        $this->assertGreaterThan(strpos($html, 'data-routable-confirm>'), $spinner, 'inside the confirming block');
    }

    public function testTheOrdersCustomerSignedInIsOfferedTheirOrderOnceItTakesLong(): void
    {
        $order = $this->keyed();
        $this->urls->signedIn = $order->customerId();
        $this->assertGreaterThan(0, $this->urls->signedIn);

        $html = $this->view()->confirming($order, self::HOME);

        $this->assertStringContainsString(
            '<p class="routable-confirm__link" data-routable-confirm-link hidden><a href="' . htmlspecialchars((string) $this->urls->orderUrl($order), ENT_QUOTES, 'UTF-8') . '" class="button">View your order</a></p>',
            $html
        );
        $this->assertStringNotContainsString('Continue shopping', $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function styledSteps(): iterable
    {
        yield 'confirming' => ['confirming'];
        yield 'pay' => ['pay'];
        yield 'done' => ['done'];
    }

    #[DataProvider('styledSteps')]
    public function testEveryStepCarriesThePagesStylesOnce(string $step): void
    {
        $view = $this->view();
        $order = $this->keyed();

        $html = match ($step) {
            'confirming' => $view->confirming($order, self::HOME),
            'pay' => $view->pay($order, self::FORM, ''),
            default => $view->done($order, self::HOME),
        };

        $this->assertSame(1, substr_count($html, '<style>'), 'the styles, once');
        $this->assertStringStartsWith('<style>', $html, 'before the content, so nothing shows unstyled');
        $style = (string) strstr(substr($html, 7), '</style>', true);
        foreach (['.routable-confirm__spinner', '@keyframes', 'prefers-reduced-motion', '.routable-pay', '.routable-done', '.routable-voucher', '.routable-pay__button[aria-busy="true"] {', '.routable-pay__button[aria-busy="true"]::after {'] as $rule) {
            $this->assertStringContainsString($rule, $style);
        }
        $this->assertStringNotContainsString('</', $style, 'nothing ends the style early');
    }

    public function testThePayButtonShowsItIsBusyOnceSubmitted(): void
    {
        $html = $this->view()->pay($this->keyed(), self::FORM, '');

        $this->assertStringContainsString('<button type="submit" class="button routable-pay__button" data-routable-pay-button>Pay now</button>', $html);
        $this->assertStringContainsString('<p class="routable-pay__total">Total: 19.99 EUR</p>', $html);
        $this->assertSame(1, preg_match('/window\.routablePay = (\{.*?\});<\/script>/s', $html, $m));
        $this->assertSame(['form' => '#' . OrderPageView::FORM_ID], json_decode($m[1], true));
        $this->assertStringContainsString('startPay', $html, 'the script is in the page');
        $this->assertLessThan(strrpos($html, 'startPay'), strpos($html, '</form>'), 'after the form it watches');
    }

    public function testThankYouIsStyled(): void
    {
        $order = $this->keyed();

        $html = $this->view()->done($order, self::HOME);

        $this->assertStringContainsString('<div class="routable-done"><p class="routable-done__message">Order ' . $order->number() . ' is paid.</p>', $html);
        $this->assertStringContainsString('<a href="' . self::HOME . '" class="button">Continue shopping</a>', $html);
    }

    public function testWaitingOnAVoucherNeverAsksToKeepThePageOpen(): void
    {
        $html = $this->view()->confirming($this->waiting(), self::HOME);

        $this->assertStringContainsString('data-routable-confirm-message role="status" aria-live="polite">Waiting for your payment. This page updates once it arrives.</p>', $html);
        $this->assertStringNotContainsString('keep this page open', $html, 'neither on the page nor for the checks');
    }

    public function testTheVoucherIsStyled(): void
    {
        $html = $this->view()->confirming($this->waiting(), self::HOME);

        $this->assertStringContainsString('<table class="routable-voucher__details">', $html);
    }

    public function testPayingAgainOnThePaymentPageIsOneButton(): void
    {
        $html = $this->view()->pay($this->keyed(), self::FORM, '');

        $this->assertStringContainsString('19.99 EUR', $html);
        $this->assertStringContainsString(self::FORM, $html);
        $this->assertStringContainsString('<button type="submit"', $html);
        $this->assertStringNotContainsString('data-routable-card-fields', $html);
        $this->assertStringNotContainsString('name="routable_method"', $html);
        $this->assertStringContainsString('</form></div>', $html);
    }

    public function testPayingAgainInlineHasTheCardFieldsInTheForm(): void
    {
        $html = $this->view(['MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline'])->pay($this->keyed(), self::FORM, '');

        $this->assertStringContainsString('data-routable-card-fields', $html);
        $this->assertStringContainsString('"form":"#routable_pay"', $html);
        $form = substr($html, (int) strpos($html, self::FORM));
        $this->assertStringContainsString('name="routable_card_token"', $form, 'the token goes in the pay form');
    }

    public function testChoosingOffersTheTickedMethodsWithThePickedOneTicked(): void
    {
        $html = $this->view(['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'card, ideal'])->pay($this->keyed(), self::FORM, 'ideal');

        $this->assertStringContainsString('name="routable_method" value="card"', $html);
        $this->assertMatchesRegularExpression('/value="ideal"[^>]* checked/', $html);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function cardFieldsOnThePayPage(): iterable
    {
        $inline = ['MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline'];
        yield 'inline, one option' => [$inline, true];
        yield 'inline, card among the methods' => [$inline + ['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'card, ideal'], true];
        yield 'inline, card not among them' => [$inline + ['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'ideal'], false];
        yield 'redirect' => [[], false];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('cardFieldsOnThePayPage')]
    public function testThePayPageHasCardFieldsOnlyWhenCardIsPaidInThem(array $settings, bool $want): void
    {
        $this->assertSame($want, str_contains($this->view($settings)->pay($this->keyed(), self::FORM, ''), 'data-routable-card-fields'));
    }

    public function testThankYouNamesTheOrder(): void
    {
        $order = $this->keyed();

        $this->assertStringContainsString('Order ' . $order->number() . ' is paid', $this->view()->done($order, self::HOME));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function steps(): iterable
    {
        yield 'confirming' => ['confirming'];
        yield 'pay' => ['pay'];
        yield 'done' => ['done'];
    }

    #[DataProvider('steps')]
    public function testNothingTheShopperCanReadSaysRoutable(string $step): void
    {
        $view = $this->view([
            'MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline',
            'MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose',
            'MODULE_PAYMENT_ROUTABLE_METHODS' => 'card, paypal, klarna, afterpay, affirm, amazon_pay, cashapp, ideal, bancontact, p24, trustly',
        ]);
        $order = $this->keyed();

        $html = match ($step) {
            'confirming' => $view->confirming($order, self::HOME),
            'pay' => $view->pay($order, self::FORM, ''),
            default => $view->done($order, self::HOME),
        };
        preg_match_all('/window\.\w+ = (\{.*?\});<\/script>/s', $html, $configs);
        $text = strip_tags((string) preg_replace('/<(script|style)\b.*?<\/\1>/is', '', $html));
        preg_match_all('/\b(?:alt|title|placeholder|aria-label|value)="([^"]*)"/i', $html, $attributes);

        $this->assertStringNotContainsStringIgnoringCase('routable', $text);
        $this->assertStringNotContainsStringIgnoringCase('routable', implode(' ', array_diff($attributes[1], ['routable_card_token'])));
        foreach ($configs[1] as $config) {
            $this->assertStringNotContainsStringIgnoringCase('routable', (string) json_encode(json_decode($config, true)['i18n'] ?? null));
        }
        $this->assertStringNotContainsStringIgnoringCase('routable', $view->heading($step, $order));
    }
}
