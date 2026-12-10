<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Orders;

use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Orders\Orders;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Tests\Fakes\SqliteDatabase;

final class OrderTest extends TestCase
{
    private SqliteDatabase $db;

    protected function setUp(): void
    {
        $this->db = new SqliteDatabase();
    }

    public function testPayingAgainShowsTheMethodPickedNow(): void
    {
        [$id, $otherId] = [$this->db->addOrder(), $this->db->addOrder()];

        (new Orders($this->db))->find($id)?->showPaymentMethod('Pay "fast"');

        $title = fn (int $of): string => (string) $this->db->value('SELECT payment_method FROM orders WHERE orders_id = ?', [$of]);
        $this->assertSame('Pay "fast"', $title($id));
        $this->assertNotSame('Pay "fast"', $title($otherId));
    }

    public function testReadsTheOrder(): void
    {
        $id = $this->db->addOrder(['order_total' => '20.00', 'currency' => 'GBP', 'currency_value' => '0.8500', 'customers_id' => 9]);

        $order = (new Orders($this->db))->find($id);

        $this->assertNotNull($order);
        $this->assertSame([$id, 9, 'GBP', 1700, 'routable'], [$order->id(), $order->customerId(), $order->currency(), $order->totalMinor(), $order->paymentModule()]);
        $this->assertSame('ada@example.com', $order->email());
        $this->assertSame('DE', $order->billingCountry());
    }

    public function testATotalInTheStoresCurrencyIsRoundedInTheShoppersOwn(): void
    {
        $id = $this->db->addOrder(['order_total' => '19.99', 'currency' => 'JPY', 'currency_value' => '161.2345']);

        $this->assertSame(3223, (new Orders($this->db))->find($id)?->totalMinor());
    }

    /**
     * @return iterable<string, array{string, float}>
     */
    public static function rates(): iterable
    {
        yield 'a rate' => ['161.2345', 161.2345];
        yield 'none is the store currency' => ['', 1.0];
        yield 'zero is unusable' => ['0', 1.0];
        yield 'not a number' => ['abc', 1.0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rates')]
    public function testTheCurrencyRate(string $rate, float $want): void
    {
        $id = $this->db->addOrder(['currency_value' => $rate]);

        $this->assertSame($want, (new Orders($this->db))->find($id)?->currencyRate());
    }

    public function testNoOrderNoObject(): void
    {
        $this->assertNull((new Orders($this->db))->find(404));
    }

    public function testMetaIsWrittenOnSaveOnly(): void
    {
        $id = $this->db->addOrder();
        $orders = new Orders($this->db);
        $order = $orders->find($id);
        $this->assertNotNull($order);

        $order->setMeta(OrderMeta::PAYMENT_ID, 'pay_1');
        $this->assertSame('pay_1', $order->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame('', $orders->find($id)?->meta(OrderMeta::PAYMENT_ID), 'not saved yet');

        $order->save();
        $this->assertSame('pay_1', $orders->find($id)?->meta(OrderMeta::PAYMENT_ID));

        $order->setMeta(OrderMeta::PAYMENT_ID, 'pay_2');
        $order->deleteMeta(OrderMeta::ATTEMPT);
        $order->save();
        $this->assertSame('pay_2', $orders->find($id)?->meta(OrderMeta::PAYMENT_ID));

        $order->deleteMeta(OrderMeta::PAYMENT_ID);
        $order->save();
        $this->assertSame('', $orders->find($id)?->meta(OrderMeta::PAYMENT_ID));
    }

    public function testEveryPaymentOfAnOrderFindsIt(): void
    {
        $id = $this->db->addOrder();
        $other = $this->db->addOrder();
        $orders = new Orders($this->db);
        $order = $orders->find($id);
        $this->assertNotNull($order);

        $order->setMeta(OrderMeta::PAYMENT_ID, 'pay_1');
        $order->save();
        $order->setMeta(OrderMeta::PAYMENT_ID, 'pay_2');
        $order->save();

        $this->assertSame($id, $orders->byPayment('pay_1')?->id());
        $this->assertSame($id, $orders->byPayment('pay_2')?->id());
        $this->assertNull($orders->byPayment('pay_3'));
        $this->assertNotSame($other, $orders->byPayment('pay_1')?->id());
    }

    public function testANoteIsHiddenFromTheShopper(): void
    {
        $id = $this->db->addOrder();
        $order = (new Orders($this->db))->find($id);
        $this->assertNotNull($order);

        $order->note('Routable payment pay_1 started.');

        $this->assertSame([['orders_status_id' => '1', 'customer_notified' => '-1', 'comments' => 'Routable payment pay_1 started.']], $this->db->history($id));
    }

    public function testAStatusChangeShowsTheShopperOnlyTheStatus(): void
    {
        $id = $this->db->addOrder();
        $order = (new Orders($this->db))->find($id);
        $this->assertNotNull($order);

        $order->changeStatus(2, 'Routable payment pay_1 approved.');

        $this->assertSame(
            [
                ['orders_status_id' => '2', 'customer_notified' => '0', 'comments' => ''],
                ['orders_status_id' => '2', 'customer_notified' => '-1', 'comments' => 'Routable payment pay_1 approved.'],
            ],
            $this->db->history($id)
        );
        $this->assertSame(2, (new Orders($this->db))->find($id)?->statusId());
    }

    public function testStatusZeroLeavesTheStatusAndOnlyNotes(): void
    {
        $id = $this->db->addOrder();
        $order = (new Orders($this->db))->find($id);
        $this->assertNotNull($order);

        $order->changeStatus(0, 'A note.');

        $this->assertSame([['orders_status_id' => '1', 'customer_notified' => '-1', 'comments' => 'A note.']], $this->db->history($id));
    }

    public function testATotalThatIsNotANumberIsRefused(): void
    {
        $id = $this->db->addOrder(['order_total' => 'abc']);
        $order = (new Orders($this->db))->find($id);
        $this->assertInstanceOf(Order::class, $order);

        $this->expectException(\InvalidArgumentException::class);
        $order->totalMinor();
    }
}
