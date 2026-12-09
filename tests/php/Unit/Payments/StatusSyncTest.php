<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Payments;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Payments\OrderBusyException;
use Routable\ZenCart\Payments\OrderLock;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\Outcome;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\TestCase;

final class StatusSyncTest extends TestCase
{
    private function sync(): StatusSync
    {
        return new StatusSync($this->clients(), $this->locks(), $this->logger(), $this->orders, $this->settings(), $this->urls->site());
    }

    public function testASucceededPaymentPaysTheOrderOnce(): void
    {
        $order = $this->orderWithPayment();

        $this->assertSame(Outcome::Approved, $this->sync()->apply($order, self::payment(['status' => 'succeeded'])));
        $this->assertSame(Outcome::Approved, $this->sync()->apply($this->fresh($order), self::payment(['status' => 'succeeded'])));

        $paid = $this->fresh($order);
        $this->assertSame('pay_1', $paid->meta(OrderMeta::PAID_BY));
        $this->assertSame(self::PAID, $paid->statusId());
        $this->assertSame(['Routable payment pay_1 approved.'], $this->notes($paid));
        $this->assertSame([''], $this->notes($paid, false), 'the shopper sees the status only');
        $this->assertTrue(StatusSync::isPaid($paid));
    }

    /**
     * @return iterable<string, array{string, string, Outcome}>
     */
    public static function outcomes(): iterable
    {
        yield 'awaiting a card' => ['requires_payment_method', 'redirect', Outcome::Pending];
        yield 'processing' => ['processing', 'redirect', Outcome::Pending];
        yield 'held before capture' => ['requires_capture', 'redirect', Outcome::Pending];
        yield '3-D Secure' => ['requires_action', 'inline', Outcome::Action];
        yield 'declined on the payment page waits' => ['declined', 'redirect', Outcome::Pending];
        yield 'declined in the card fields fails' => ['declined', 'inline', Outcome::Failed];
        yield 'failed' => ['failed', 'redirect', Outcome::Failed];
        yield 'canceled' => ['canceled', 'redirect', Outcome::Failed];
        yield 'expired' => ['expired', 'redirect', Outcome::Failed];
        yield 'refunded since' => ['refunded', 'redirect', Outcome::Approved];
    }

    #[DataProvider('outcomes')]
    public function testEachStatusOutcome(string $status, string $integration, Outcome $want): void
    {
        $order = $this->orderWithPayment(meta: [OrderMeta::INTEGRATION => $integration]);

        $this->assertSame($want, $this->sync()->apply($order, self::payment(['status' => $status])));
        $this->assertSame($status, $this->fresh($order)->meta(OrderMeta::PAYMENT_STATUS));
    }

    public function testAFailureMarksTheOrderFailedOnceWithWhy(): void
    {
        $order = $this->orderWithPayment();

        $this->sync()->apply($order, self::payment(FakeApi::declined('Insufficient funds.')));
        $this->sync()->apply($this->fresh($order), self::payment(FakeApi::declined('Insufficient funds.')));

        $failed = $this->fresh($order);
        $this->assertSame(self::FAILED, $failed->statusId());
        $this->assertSame('yes', $failed->meta(OrderMeta::FAILED));
        $this->assertSame(['Routable payment pay_1 failed: Insufficient funds.'], $this->notes($failed));
    }

    public function testAFailureNeverUnpaysAPaidOrder(): void
    {
        $order = $this->orderWithPayment(meta: [OrderMeta::PAID_BY => 'pay_1']);

        $this->assertSame(Outcome::Failed, $this->sync()->apply($order, self::payment(['status' => 'failed'])));

        $this->assertSame(self::PENDING, $this->fresh($order)->statusId());
        $this->assertNotSame([], $this->log->with('A payment failed on a paid order'));
    }

    public function testAPaymentForAnotherTotalIsLetGoAndNotedForARefund(): void
    {
        $order = $this->orderWithPayment();

        $this->assertSame(Outcome::Pending, $this->sync()->apply($order, self::payment(['status' => 'succeeded', 'amount' => 999])));
        $this->sync()->apply($this->fresh($order), self::payment(['status' => 'succeeded', 'amount' => 999]));

        $left = $this->fresh($order);
        $this->assertFalse(StatusSync::isPaid($left));
        $this->assertSame('', $left->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame(['pay_1'], StatusSync::canceled($left));
        $this->assertTrue(StatusSync::wasLetGo($left));
        $this->assertCount(1, $this->notes($left), 'noted once');
        $this->assertStringContainsString('Refund pay_1 in your Routable dashboard', $this->notes($left)[0]);
    }

    public function testAnEarlierPaymentThatSucceededPaysAnUnpaidOrder(): void
    {
        $order = $this->orderWithPayment('pay_2', 'requires_payment_method', [OrderMeta::CANCELED_PAYMENTS => 'pay_1']);
        $this->api->json('POST /payments/pay_2/cancel', FakeApi::payment(['id' => 'pay_2', 'status' => 'canceled']));

        $this->assertSame(Outcome::Approved, $this->sync()->apply($order, self::payment(['status' => 'succeeded'])));

        $paid = $this->fresh($order);
        $this->assertSame('pay_1', $paid->meta(OrderMeta::PAID_BY));
        $this->assertSame('pay_1', $paid->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame(['pay_1', 'pay_2'], StatusSync::canceled($paid), 'the one it replaced stays listed');
        $this->assertCount(1, $this->api->to('POST /payments/pay_2/cancel'), 'and is closed while it was still open');
    }

    public function testAnEarlierPaymentThatSucceededOnAPaidOrderIsNotedForARefund(): void
    {
        $order = $this->orderWithPayment('pay_2', 'succeeded', [OrderMeta::CANCELED_PAYMENTS => 'pay_1', OrderMeta::PAID_BY => 'pay_2']);

        $this->sync()->apply($order, self::payment(['status' => 'succeeded']));
        $this->sync()->apply($this->fresh($order), self::payment(['status' => 'succeeded']));

        $this->assertSame(['Routable payment pay_1 also succeeded, but this order is paid by pay_2. Refund pay_1 in your Routable dashboard.'], $this->notes($this->fresh($order)));
    }

    public function testAPaymentThatIsNotTheOrdersChangesNothing(): void
    {
        $order = $this->orderWithPayment('pay_2');
        $sync = $this->sync();

        $this->assertSame(Outcome::Pending, $sync->sync($order, 'pay_9'));
        $this->assertSame('not_this_order', $sync->leftAlone());
        $this->assertSame([], $this->api->requests);
    }

    public function testAnApprovalWhileAnotherRequestHoldsTheStatusLockIsRetried(): void
    {
        $order = $this->orderWithPayment();
        $this->locks()->acquire($order->id(), 30, OrderLock::STATUS);
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));

        $this->expectException(OrderBusyException::class);
        try {
            $this->sync()->sync($order, 'pay_1');
        } finally {
            $this->assertFalse(StatusSync::isPaid($this->fresh($order)));
        }
    }

    public function testAnApprovalForAPaymentReplacedMeanwhileIsRetried(): void
    {
        $order = $this->orderWithPayment();
        $stale = $this->fresh($order);
        $order->setMeta(OrderMeta::PAYMENT_ID, 'pay_2');
        $order->save();
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $stale->setMeta(OrderMeta::CANCELED_PAYMENTS, '');

        $this->expectException(OrderBusyException::class);
        $this->sync()->sync($stale, 'pay_1');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, Outcome, string, bool}>
     */
    public static function adoptions(): iterable
    {
        yield 'made for this order, succeeded: pays it' => [['status' => 'succeeded'], Outcome::Approved, '', true];
        yield 'made for this order, failed: left' => [['status' => 'failed'], Outcome::Failed, 'not_succeeded', false];
        yield 'another store' => [['status' => 'succeeded', 'metadata' => ['zc_order_id' => '1', 'zc_site' => 'https://other.example/']], Outcome::Pending, 'not_this_order', false];
        yield 'another order' => [['status' => 'succeeded', 'metadata' => ['zc_order_id' => '2', 'zc_site' => 'https://shop.example/']], Outcome::Pending, 'not_this_order', false];
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('adoptions')]
    public function testAnUntrackedPaymentIsAdoptedOnlyWhenMadeForTheOrder(array $payment, Outcome $want, string $reason, bool $paid): void
    {
        $order = $this->order();
        $this->api->json('GET /payments/pay_7', FakeApi::payment(['id' => 'pay_7'] + $payment));
        $sync = $this->sync();

        $this->assertSame($want, $sync->adopt($order, 'pay_7'));
        $this->assertSame($reason, $sync->leftAlone());
        $this->assertSame($paid, StatusSync::isPaid($this->fresh($order)));
    }

    public function testRefreshAsksTheApiUnlessTheOrderIsSettled(): void
    {
        $paid = $this->orderWithPayment(meta: [OrderMeta::PAID_BY => 'pay_1']);
        $this->assertSame(Outcome::Approved, $this->sync()->refresh($paid));
        $this->assertSame([], $this->api->requests, 'paid: no call');

        $order = $this->orderWithPayment();
        $this->api->unreachable('GET /payments/pay_1');
        $this->assertSame(Outcome::Pending, $this->sync()->refresh($order), 'no answer: still pending');

        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $this->assertSame(Outcome::Approved, $this->sync()->refresh($this->fresh($order)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function messages(): iterable
    {
        yield 'the decline' => [FakeApi::declined('Do not honour.'), 'Do not honour.'];
        yield 'no decline message' => [FakeApi::declined(null), 'Your card was declined. Please try another card.'];
        yield 'tags stripped' => [FakeApi::declined('<b>Lost</b> card'), 'Lost card'];
        yield 'expired' => [['status' => 'expired'], 'Your payment session expired. Please try again.'];
        yield 'canceled' => [['status' => 'canceled'], 'Your payment was cancelled. Please try again.'];
        yield 'at most 255' => [FakeApi::declined(str_repeat('a', 300)), str_repeat('a', 255)];
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('messages')]
    public function testTheShoppersMessage(array $payment, string $want): void
    {
        $this->assertSame($want, StatusSync::messageOf(self::payment($payment)));
    }

    public function testPaysComparesTheAmountAndCurrencyNow(): void
    {
        $order = $this->order();

        $this->assertTrue(StatusSync::pays($order, self::payment()));
        $this->assertFalse(StatusSync::pays($order, self::payment(['currency' => 'GBP'])));
        $this->assertFalse(StatusSync::pays($order, self::payment(['amount' => 2000])));
    }

    public function testMadeForChecksTheOrderAndTheStore(): void
    {
        $order = $this->order();
        $sync = $this->sync();

        $this->assertTrue($sync->madeFor($order, ['zc_order_id' => '1', 'zc_site' => 'https://shop.example/']));
        $this->assertFalse($sync->madeFor($order, ['zc_order_id' => '1']));
        $this->assertFalse($sync->madeFor($order, ['zc_order_id' => 1, 'zc_site' => 'https://shop.example/']));
    }

    public function testBelongsToTheOrderCurrentOrEarlier(): void
    {
        $order = $this->orderWithPayment('pay_2', meta: [OrderMeta::CANCELED_PAYMENTS => 'pay_1']);

        $this->assertTrue(StatusSync::belongs($order, 'pay_2'));
        $this->assertTrue(StatusSync::belongs($order, 'pay_1'));
        $this->assertFalse(StatusSync::belongs($order, 'pay_3'));
        $this->assertFalse(StatusSync::belongs($order, ''));
    }

    public function testWithoutAFailedStatusTheOrderKeepsItsStatusAndIsStillNoted(): void
    {
        $this->settings(['MODULE_PAYMENT_ROUTABLE_FAILED_STATUS_ID' => '0']);
        $order = $this->orderWithPayment();

        $this->sync()->apply($order, self::payment(['status' => 'failed']));

        $this->assertSame(self::PENDING, $this->fresh($order)->statusId());
        $this->assertSame('yes', $this->fresh($order)->meta(OrderMeta::FAILED));
    }

    public function testAPaidOrderNeverMovesBack(): void
    {
        $order = $this->orderWithPayment();
        $this->sync()->apply($order, self::payment(['status' => 'succeeded']));

        $this->sync()->apply($this->fresh($order), self::payment(['status' => 'failed']));

        $this->assertSame(self::PAID, $this->fresh($order)->statusId());
        $this->assertInstanceOf(Order::class, $this->fresh($order));
    }
}
