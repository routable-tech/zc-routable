<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Checkout;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\ZenCart\Checkout\OrderPage;
use Routable\ZenCart\Checkout\PageResult;
use Routable\ZenCart\Db\Schema;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Orders\OrderKey;
use Routable\ZenCart\Payments\OrderLock;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\Fakes\FakeUrls;
use Routable\ZenCart\Tests\TestCase;

/**
 * The order's own page (confirming a payment, paying again) and the browser's status check.
 */
final class OrderPageTest extends TestCase
{
    private string $key = '';

    private function page(): OrderPage
    {
        $settings = $this->settings();
        $status = new StatusSync($this->clients(), $this->locks(), $this->logger(), $this->orders, $settings, FakeUrls::SITE);

        return new OrderPage($status, $this->locks(), $this->urls);
    }

    /**
     * An order with a current payment and its key.
     *
     * @param array<string, string> $meta
     */
    private function keyed(string $status = 'requires_payment_method', array $meta = []): Order
    {
        $order = $this->orderWithPayment('pay_1', $status, $meta + [OrderMeta::INTEGRATION => 'redirect']);
        $this->key = OrderKey::issue($order);
        $order->save();

        return $this->fresh($order);
    }

    private function success(Order $order): string
    {
        return $this->urls->success($order);
    }

    // The key.

    public function testAKeyIsIssuedOnceAndMatchesOnlyItself(): void
    {
        $order = $this->order();

        $key = OrderKey::issue($order);
        $order->save();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $key);
        $this->assertSame($key, OrderKey::issue($this->fresh($order)), 'issued once');
        $this->assertTrue(OrderKey::matches($this->fresh($order), $key));
        foreach (['', strtoupper($key), substr($key, 0, 31), $key . 'a', 'x'] as $wrong) {
            $this->assertFalse(OrderKey::matches($this->fresh($order), $wrong), $wrong);
        }
        $this->assertFalse(OrderKey::matches($this->order(), ''), 'an order without a key opens to none');
    }

    /**
     * @return iterable<string, array{callable(self): array{?Order, string}}>
     */
    public static function strangers(): iterable
    {
        yield 'no order' => [static fn (self $t): array => [null, 'k']];
        yield 'a wrong key' => [static fn (self $t): array => [$t->keyed(), 'wrong']];
        yield 'no key' => [static fn (self $t): array => [$t->keyed(), '']];
        yield 'another module' => [static function (self $t): array {
            $order = $t->order(['payment_module_code' => 'cod']);
            $key = OrderKey::issue($order);
            $order->save();

            return [$order, $key];
        }];
    }

    /**
     * @param callable(self): array{?Order, string} $given
     */
    #[DataProvider('strangers')]
    public function testOnlyTheOrdersKeyOpensItsPagesWithoutSayingWhetherItExists(callable $given): void
    {
        [$order, $key] = $given($this);

        $this->assertEquals(PageResult::notFound(), $this->page()->confirm($order, $key));
        $this->assertEquals(PageResult::notFound(), $this->page()->pay($order, $key));
        $this->assertEquals(PageResult::notFound(), $this->page()->done($order, $key));
        $this->assertSame([404, ['code' => 'not_found']], $this->page()->poll($order, $key));
        $this->assertSame([], $this->api->requests);
    }

    // Confirming.

    public function testAPaidOrderGoesToItsThankYouPageWithoutACall(): void
    {
        $order = $this->keyed('succeeded', [OrderMeta::PAID_BY => 'pay_1']);

        $this->assertEquals(PageResult::redirect($this->success($order)), $this->page()->confirm($order, $this->key));
        $this->assertSame([], $this->api->requests);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function returns(): iterable
    {
        yield 'approved' => [['status' => 'succeeded'], 'success', ''];
        yield 'declined with a message' => [FakeApi::declined('Insufficient funds.'), 'pay', 'Insufficient funds.'];
        yield 'expired' => [['status' => 'expired'], 'pay', 'Your payment session expired. Please try again.'];
        yield 'still processing' => [['status' => 'processing'], 'show', ''];
        yield 'partly paid in crypto' => [['status' => 'partially_paid'], 'show', ''];
        yield 'still on 3-D Secure' => [['status' => 'requires_action'], 'show', ''];
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('returns')]
    public function testTheReturnFollowsThePaymentAsTheApiHasIt(array $payment, string $where, string $message): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment($payment));
        $order = $this->keyed();

        $result = $this->page()->confirm($order, $this->key);

        $want = match ($where) {
            'success' => PageResult::redirect($this->success($order)),
            'pay' => PageResult::redirect($this->urls->payUrl($order), $message),
            default => PageResult::show(),
        };
        $this->assertEquals($want, $result);
    }

    public function testNoAnswerFromTheApiShowsThePageWhichKeepsChecking(): void
    {
        $this->api->unreachable('GET /payments/pay_1');

        $this->assertEquals(PageResult::show(), $this->page()->confirm($this->keyed(), $this->key));
    }

    public function testAFailureSavedEarlierSendsTheShopperToPayAgain(): void
    {
        $order = $this->keyed('failed', [OrderMeta::FAILED => 'yes']);

        $this->assertEquals(PageResult::redirect($this->urls->payUrl($order), 'Your card was declined. Please try another card.'), $this->page()->confirm($order, $this->key));
        $this->assertSame([], $this->api->requests);
    }

    public function testAPaymentLetGoForAnotherTotalSendsTheShopperToPayAgain(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->setTotal($this->keyed(), '29.99');

        $this->assertEquals(PageResult::redirect($this->urls->payUrl($order), 'Your order total changed. Please pay again.'), $this->page()->confirm($order, $this->key));
        $this->assertFalse(StatusSync::isPaid($this->fresh($order)));
    }

    // Paying again.

    public function testAnUnpaidOrderShowsItsPayPage(): void
    {
        $this->assertEquals(PageResult::show(), $this->page()->pay($this->keyed('failed', [OrderMeta::FAILED => 'yes']), $this->key));
    }

    public function testAPaidOrderNeverShowsItsPayPage(): void
    {
        $order = $this->keyed('succeeded', [OrderMeta::PAID_BY => 'pay_1']);

        $this->assertEquals(PageResult::redirect($this->success($order)), $this->page()->pay($order, $this->key));
    }

    public function testAPaymentStillGoingSendsTheShopperToWaitForIt(): void
    {
        $order = $this->keyed('processing');

        $this->assertEquals(PageResult::redirect($this->urls->returnUrl($order)), $this->page()->pay($order, $this->key));
    }

    public function testAPaymentLeftAtPayPalOrTheBankCanBeGoneOnWith(): void
    {
        $order = $this->keyed('requires_action');

        $this->assertEquals(PageResult::show(), $this->page()->pay($order, $this->key));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function vouchers(): iterable
    {
        yield 'still to pay: the page that shows it' => ['+3 days', true];
        yield 'run out: pay another way' => ['-1 day', false];
    }

    #[DataProvider('vouchers')]
    public function testAVoucherToPayIsShownRatherThanPaidNextTo(string $expires, bool $shown): void
    {
        $voucher = (string) json_encode([
            'method' => 'multibanco', 'entity' => '12345', 'reference' => '123456789', 'amount' => 1999, 'currency' => 'EUR',
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($expires)), 'url' => 'https://go.example.com/go/abc',
        ]);
        $order = $this->keyed('requires_action', [OrderMeta::VOUCHER => $voucher]);
        $this->assertNotNull(\Routable\ZenCart\Payments\Voucher::ofOrder($order), 'a voucher');

        $want = $shown ? PageResult::redirect($this->urls->returnUrl($order)) : PageResult::show();
        $this->assertEquals($want, $this->page()->pay($order, $this->key));
    }

    public function testAnOrderPartlyPaidInCryptoIsNeverPaidAgainInFull(): void
    {
        $order = $this->keyed('partially_paid');

        $this->assertEquals(PageResult::redirect($this->urls->returnUrl($order)), $this->page()->pay($order, $this->key));
    }

    // Thank you.

    public function testAPaidOrderShowsItsThankYouPage(): void
    {
        $this->assertEquals(PageResult::show(), $this->page()->done($this->keyed('succeeded', [OrderMeta::PAID_BY => 'pay_1']), $this->key));
    }

    public function testAnUnpaidOrderNeverSaysThankYou(): void
    {
        $order = $this->keyed('processing');

        $this->assertEquals(PageResult::redirect($this->urls->returnUrl($order)), $this->page()->done($order, $this->key));
        $this->assertEquals(PageResult::notFound(), $this->page()->done($order, 'wrong'));
        $this->assertSame([], $this->api->requests);
    }

    // The browser's check.

    /**
     * @return iterable<string, array{array<string, mixed>, callable(self, Order): array<string, mixed>}>
     */
    public static function polls(): iterable
    {
        yield 'approved' => [['status' => 'succeeded'], static fn (self $t, Order $o): array => ['status' => 'approved', 'redirect' => $t->urls->success($o)]];
        yield 'failed' => [FakeApi::declined('Insufficient funds.'), static fn (self $t, Order $o): array => ['status' => 'failed', 'redirect' => $t->urls->returnUrl($o), 'message' => 'Insufficient funds.']];
        yield '3-D Secure' => [
            ['status' => 'requires_action', 'next_action' => ['type' => 'three_d_secure', 'url' => 'https://acs.example/3ds', 'expires_at' => '2026-12-08T10:15:00Z']],
            static fn (self $t, Order $o): array => ['status' => 'action', 'redirect' => 'https://acs.example/3ds'],
        ];
        yield '3-D Secure without an https address' => [
            ['status' => 'requires_action', 'next_action' => ['type' => 'three_d_secure', 'url' => 'javascript:alert(1)', 'expires_at' => '2026-12-08T10:15:00Z']],
            static fn (self $t, Order $o): array => ['status' => 'pending'],
        ];
        yield 'processing' => [['status' => 'processing'], static fn (self $t, Order $o): array => ['status' => 'pending']];
    }

    /**
     * @param array<string, mixed>                              $payment
     * @param callable(self, Order): array<string, mixed>       $want
     */
    #[DataProvider('polls')]
    public function testTheCheckAnswersThePaymentsStatus(array $payment, callable $want): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment($payment));
        $order = $this->keyed();

        $this->assertSame([200, $want($this, $order)], $this->page()->poll($order, $this->key));
    }

    public function testTheApiIsAskedAtMostOnceEveryFewSeconds(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'processing']));
        $order = $this->keyed();

        $this->page()->poll($order, $this->key);
        $this->assertSame([200, ['status' => 'pending']], $this->page()->poll($this->fresh($order), $this->key), 'the saved status answers');
        $this->assertCount(1, $this->api->requests);

        $this->db->execute('UPDATE ' . $this->db->table(Schema::LOCKS) . ' SET expires_at = ?', [time() - 1]);
        $this->page()->poll($this->fresh($order), $this->key);
        $this->assertCount(2, $this->api->requests);
    }

    public function testAPaidOrderIsAnsweredWithoutACall(): void
    {
        $order = $this->keyed('succeeded', [OrderMeta::PAID_BY => 'pay_1']);

        $this->assertSame([200, ['status' => 'approved', 'redirect' => $this->success($order)]], $this->page()->poll($order, $this->key));
        $this->assertSame([], $this->api->requests);
    }

    public function testAPaymentLetGoIsAFailureWithItsMessage(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->setTotal($this->keyed(), '29.99');

        $this->assertSame(
            [200, ['status' => 'failed', 'redirect' => $this->urls->returnUrl($order), 'message' => 'Your order total changed. Please pay again.']],
            $this->page()->poll($order, $this->key)
        );
    }

    public function testTheCheckNeverHoldsTheOrderLock(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'processing']));
        $order = $this->keyed();

        $this->page()->poll($order, $this->key);

        $this->assertTrue($this->locks()->acquire($order->id()), 'paying is never kept waiting by the check');
        $this->assertFalse($this->locks()->acquire($order->id(), 3, OrderLock::POLL));
    }

    private function setTotal(Order $order, string $total): Order
    {
        $this->db->execute('UPDATE orders SET order_total = ? WHERE orders_id = ?', [$total, $order->id()]);

        return $this->fresh($order);
    }
}
