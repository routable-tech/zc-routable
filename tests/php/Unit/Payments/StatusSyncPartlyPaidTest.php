<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Payments;

use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\Outcome;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Tests\TestCase;
use Routable\ZenCart\Vendor\Routable\Resource\Payment;

/**
 * An order paid in crypto that came short (operator, 2026-12-10): it waits as pending with a note of what arrived while
 * the customer can pay the rest, then is paid once the rest arrives; coins after the payment expired still count.
 */
final class StatusSyncPartlyPaidTest extends TestCase
{
    private const NOTE = 'Routable payment pay_1 is partly paid: 30.00 EUR of 49.99 EUR received, 19.99 EUR remaining. The customer can pay the rest in crypto on the payment page for 3 days from the first coins; after that, settle it with them.';

    private function sync(): StatusSync
    {
        return new StatusSync($this->clients(), $this->locks(), $this->logger(), $this->orders, $this->settings(), $this->urls->site());
    }

    private static function partly(): Payment
    {
        return self::payment(['status' => 'partially_paid', 'amount' => 4999, 'currency' => 'EUR', 'amount_received' => 3000, 'amount_remaining' => 1999]);
    }

    public function testPartlyPaidWaitsWithANoteOnce(): void
    {
        $order = $this->orderWithPayment();

        $this->assertSame(Outcome::Pending, $this->sync()->apply($order, self::partly()));
        $this->assertSame(Outcome::Pending, $this->sync()->apply($this->fresh($order), self::partly()));

        $kept = $this->fresh($order);
        $this->assertSame(self::PENDING, $kept->statusId());
        $this->assertSame('partially_paid', $kept->meta(OrderMeta::PAYMENT_STATUS));
        $this->assertSame([self::NOTE], $this->notes($kept));
        $this->assertSame([], $this->notes($kept, false), 'the shopper is never emailed');
        $this->assertFalse(StatusSync::isPaid($kept));
    }

    public function testTheRestArrivingPaysTheOrder(): void
    {
        $order = $this->orderWithPayment();
        $this->sync()->apply($order, self::partly());

        $this->assertSame(Outcome::Approved, $this->sync()->apply($this->fresh($order), self::payment(['status' => 'succeeded'])));

        $this->assertSame(self::PAID, $this->fresh($order)->statusId());
    }

    public function testAnExpiredOrderGoesBackToPendingWhenCoinsCome(): void
    {
        $order = $this->orderWithPayment();
        $this->sync()->apply($order, self::payment(['status' => 'expired']));
        $this->assertSame(self::FAILED, $this->fresh($order)->statusId());

        $this->sync()->apply($this->fresh($order), self::partly());

        $kept = $this->fresh($order);
        $this->assertSame(self::PENDING, $kept->statusId());
        $this->assertNotSame('yes', $kept->meta(OrderMeta::FAILED));
        $this->assertFalse(StatusSync::isFailed($kept));
        $this->assertContains(self::NOTE, $this->notes($kept));
    }

    public function testCoinsAfterTheLinkExpiredStillPayTheOrder(): void
    {
        $order = $this->orderWithPayment();
        $this->sync()->apply($order, self::payment(['status' => 'expired']));

        $this->assertSame(Outcome::Approved, $this->sync()->apply($this->fresh($order), self::payment(['status' => 'succeeded'])));

        $this->assertSame(self::PAID, $this->fresh($order)->statusId());
        $this->assertTrue(StatusSync::isPaid($this->fresh($order)));
    }

    public function testMoreCoinsStillShortAreNotedAgain(): void
    {
        $order = $this->orderWithPayment();
        $this->sync()->apply($order, self::partly());
        $more = self::payment(['status' => 'partially_paid', 'amount' => 4999, 'currency' => 'EUR', 'amount_received' => 4000, 'amount_remaining' => 999]);

        $this->sync()->apply($this->fresh($order), $more);
        $this->sync()->apply($this->fresh($order), $more);

        $this->assertCount(2, $this->notes($this->fresh($order)));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function replaced(): iterable
    {
        yield 'unpaid order' => [[]];
        yield 'paid another way' => [[OrderMeta::PAID_BY => 'pay_2']];
    }

    /**
     * @param array<string, string> $meta
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('replaced')]
    public function testCoinsOnAReplacedPaymentAreNotedAndChangeNothingElse(array $meta): void
    {
        $order = $this->orderWithPayment('pay_2', 'requires_payment_method', $meta + [OrderMeta::CANCELED_PAYMENTS => 'pay_1']);
        $status = $order->statusId();

        $this->sync()->apply($order, self::partly());
        $this->sync()->apply($this->fresh($order), self::partly());

        $kept = $this->fresh($order);
        $this->assertSame($status, $kept->statusId());
        $this->assertSame('pay_2', $kept->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame(['Routable payment pay_1, replaced by another on this order, received 30.00 EUR of 49.99 EUR in crypto. Settle it with the customer.'], $this->notes($kept));
        $this->assertSame([], $this->notes($kept, false));
    }

    public function testABusyOrderIsLeftForTheWebhookToComeAgain(): void
    {
        $order = $this->orderWithPayment();
        $this->api->json('GET /payments/pay_1', \Routable\ZenCart\Tests\Fakes\FakeApi::payment(['status' => 'partially_paid', 'amount_received' => 3000, 'amount_remaining' => 1999]));
        $this->assertTrue($this->locks()->acquire($order->id(), 30, \Routable\ZenCart\Payments\OrderLock::STATUS));

        $this->expectException(\Routable\ZenCart\Payments\OrderBusyException::class);
        $this->sync()->sync($order, 'pay_1');
    }

    public function testAPaidOrderIsLeftAlone(): void
    {
        $order = $this->orderWithPayment(meta: [OrderMeta::PAID_BY => 'pay_1']);

        $this->sync()->apply($order, self::partly());

        $this->assertSame([], $this->notes($this->fresh($order)));
    }
}
