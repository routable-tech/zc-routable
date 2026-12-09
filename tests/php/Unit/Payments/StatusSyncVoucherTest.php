<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Payments;

use Routable\ZenCart\Payments\OrderLock;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\Outcome;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Payments\Voucher;
use Routable\ZenCart\Tests\TestCase;
use Routable\ZenCart\Vendor\Routable\Resource\Payment;

final class StatusSyncVoucherTest extends TestCase
{
    private const NOTE = 'Waiting for the customer to pay Routable payment pay_1 with Multibanco: entity 12345, reference 123 456 789, 49.99 EUR, by 2026-12-16 10:00 UTC.';

    private function sync(): StatusSync
    {
        return new StatusSync($this->clients(), $this->locks(), $this->logger(), $this->orders, $this->settings(), $this->urls->site());
    }

    /**
     * @param array<string, mixed> $voucher
     * @param array<string, mixed> $payment
     */
    private static function waiting(array $voucher = [], array $payment = []): Payment
    {
        return Payment::fromArray(VoucherTest::waitingJson($voucher, $payment));
    }

    public function testAVoucherIsKeptAndNotedOnceWithoutAStatusChange(): void
    {
        $order = $this->orderWithPayment();
        $status = $order->statusId();

        $this->assertSame(Outcome::Action, $this->sync()->apply($order, self::waiting()));
        $this->assertSame(Outcome::Action, $this->sync()->apply($this->fresh($order), self::waiting()));

        $kept = $this->fresh($order);
        $this->assertSame($status, $kept->statusId(), 'Zen Cart never cancels an unpaid order: it waits');
        $this->assertNotNull(Voucher::ofOrder($kept));
        $this->assertSame(VoucherTest::GO_LINK, Voucher::ofOrder($kept)->url);
        $this->assertSame([self::NOTE], $this->notes($kept));
        $this->assertSame([], $this->notes($kept, false), 'the shopper is never emailed');
    }

    public function testTheNoteNeverHoldsTheLink(): void
    {
        $order = $this->orderWithPayment();

        $this->sync()->apply($order, self::waiting());

        foreach ($this->notes($this->fresh($order)) as $note) {
            $this->assertStringNotContainsString('/go/', $note, 'opening it would count as the customer opening it');
        }
    }

    public function testAChangedVoucherIsKeptAndNotedAgain(): void
    {
        $order = $this->orderWithPayment();

        $this->sync()->apply($order, self::waiting());
        $this->sync()->apply($this->fresh($order), self::waiting(['reference' => '999 888 777']));

        $kept = $this->fresh($order);
        $this->assertSame('999 888 777', Voucher::ofOrder($kept)?->reference);
        $this->assertCount(2, $this->notes($kept));
    }

    public function testAVoucherWithoutAnEntityIsNotedWithoutOne(): void
    {
        $order = $this->orderWithPayment();

        $this->sync()->apply($order, self::waiting(['entity' => null]));

        $this->assertSame(['Waiting for the customer to pay Routable payment pay_1 with Multibanco: reference 123 456 789, 49.99 EUR, by 2026-12-16 10:00 UTC.'], $this->notes($this->fresh($order)));
    }

    public function testAVoucherThatCantBeRightIsNeitherKeptNorNoted(): void
    {
        $order = $this->orderWithPayment();

        $this->sync()->apply($order, self::waiting(['reference' => '<script>']));

        $kept = $this->fresh($order);
        $this->assertSame('', $kept->meta(OrderMeta::VOUCHER));
        $this->assertSame([], $this->notes($kept));
    }

    public function testAPaidOrderKeepsNoVoucher(): void
    {
        $order = $this->orderWithPayment(meta: [OrderMeta::PAID_BY => 'pay_1']);

        $this->sync()->apply($order, self::waiting());

        $kept = $this->fresh($order);
        $this->assertSame('', $kept->meta(OrderMeta::VOUCHER));
        $this->assertSame([], $this->notes($kept));
    }

    public function testAFailedOrderKeepsNoVoucher(): void
    {
        $order = $this->orderWithPayment(meta: [OrderMeta::FAILED => 'yes']);

        $this->sync()->apply($order, self::waiting());

        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::VOUCHER));
    }

    public function testAnEarlierPaymentsVoucherIsNotKept(): void
    {
        $order = $this->orderWithPayment('pay_2');

        $this->sync()->apply($order, self::waiting());

        $kept = $this->fresh($order);
        $this->assertSame('', $kept->meta(OrderMeta::VOUCHER));
        $this->assertSame([], $this->notes($kept));
    }

    public function testAPaymentReplacedMeanwhileKeepsNoVoucher(): void
    {
        $order = $this->orderWithPayment();
        $stale = $this->fresh($order);
        $order->setMeta(OrderMeta::PAYMENT_ID, 'pay_2');
        $order->save();

        $this->sync()->apply($stale, self::waiting());

        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::VOUCHER));
    }

    public function testWhileAnotherRequestHoldsTheStatusLockItIsLeft(): void
    {
        $order = $this->orderWithPayment();
        $this->locks()->acquire($order->id(), 30, OrderLock::STATUS);

        $this->assertSame(Outcome::Action, $this->sync()->apply($order, self::waiting()));

        $kept = $this->fresh($order);
        $this->assertSame('', $kept->meta(OrderMeta::VOUCHER));
        $this->assertSame([], $this->notes($kept));
    }

    public function testThePaidVoucherPaysTheOrderAndKeepsTheRecord(): void
    {
        $order = $this->orderWithPayment();
        $this->sync()->apply($order, self::waiting());

        $this->sync()->apply($this->fresh($order), self::payment(['status' => 'succeeded']));

        $paid = $this->fresh($order);
        $this->assertTrue(StatusSync::isPaid($paid));
        $this->assertSame(self::PAID, $paid->statusId());
        $this->assertNotNull(Voucher::ofOrder($paid));
    }

    public function testAnUnpaidVoucherFailsTheOrder(): void
    {
        $order = $this->orderWithPayment();
        $this->sync()->apply($order, self::waiting());

        $this->sync()->apply($this->fresh($order), self::payment(['status' => 'expired']));

        $this->assertSame(self::FAILED, $this->fresh($order)->statusId());
    }
}
