<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Admin;

use Routable\ZenCart\Admin\RefundPanel;
use Routable\ZenCart\Db\Schema;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\RefundException;
use Routable\ZenCart\Payments\Refunds;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\Fakes\FakeUrls;
use Routable\ZenCart\Payments\Voucher;
use Routable\ZenCart\Tests\TestCase;
use Routable\ZenCart\Tests\Unit\Payments\VoucherTest;
use Routable\ZenCart\Vendor\Routable\Resource\Payment;

/**
 * The payment's panel on the admin's order page: its refunds, what's left and the refund form.
 */
final class RefundPanelTest extends TestCase
{
    private const FORM = '<form name="routable_refund" action="orders.php?action=doRefund" method="post">';

    private function panel(): RefundPanel
    {
        return new RefundPanel(new Refunds($this->clients(), $this->settings(), $this->locks(), $this->db, $this->logger(), FakeUrls::SITE));
    }

    private function paid(): Order
    {
        return $this->orderWithPayment('pay_1', 'succeeded', [OrderMeta::PAID_BY => 'pay_1']);
    }

    private function addRefund(Order $order, int $amount, string $status, string $reason = '', string $id = 're_1'): void
    {
        $this->db->execute(
            'INSERT INTO ' . Schema::REFUNDS . ' (orders_id, refund_id, amount, currency, status, reason, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$order->id(), $id, $amount, 'EUR', $status, $reason, 1765188000]
        );
    }

    public function testAPaidOrderShowsItsPaymentWhatsLeftAndTheForm(): void
    {
        $order = $this->paid();
        $this->addRefund($order, 500, 'succeeded', 'Damaged <b>box</b>');

        $html = $this->panel()->html($order, self::FORM, '<input type="hidden" name="securityToken" value="t">');

        $this->assertStringContainsString('pay_1', $html);
        $this->assertStringContainsString('Left to refund: 14.99 EUR', $html);
        $this->assertStringContainsString('5.00 EUR', $html);
        $this->assertStringContainsString('Damaged &lt;b&gt;box&lt;/b&gt;', $html);
        $this->assertStringContainsString('re_1', $html);
        $this->assertStringContainsString(self::FORM, $html);
        $this->assertStringContainsString('name="routable_refund_amount"', $html);
        $this->assertStringContainsString('placeholder="14.99"', $html);
        $this->assertStringContainsString('name="routable_refund_reason"', $html);
        $this->assertStringContainsString('name="securityToken"', $html);
        $this->assertStringEndsWith('</form></div>', $html);
    }

    public function testNoFormWithNothingToRefund(): void
    {
        $order = $this->paid();
        $this->addRefund($order, 1999, 'succeeded');

        $html = $this->panel()->html($order, self::FORM, '');

        $this->assertStringContainsString('Left to refund: 0.00 EUR', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    public function testAnUnpaidOrderSaysSoWithoutAForm(): void
    {
        $html = $this->panel()->html($this->orderWithPayment('pay_1', 'requires_payment_method'), self::FORM, '');

        $this->assertStringContainsString('Not paid', $html);
        $this->assertStringContainsString('pay_1', $html, 'the current payment');
        $this->assertStringNotContainsString('<form', $html);
    }

    public function testARefundIsSentWithTheAdminsAmountAndReason(): void
    {
        $this->api->json('POST /refunds', FakeApi::refund(['amount' => 500, 'status' => 'pending']), 201);

        $message = $this->panel()->submit($this->paid(), ['routable_refund_amount' => ' 5.00 ', 'routable_refund_reason' => ' Damaged ']);

        $body = FakeApi::body($this->api->last());
        $this->assertSame(500, $body['amount']);
        $this->assertSame('Damaged', $body['metadata']['zc_reason'] ?? null);
        $this->assertSame('Refund sent.', $message);
    }

    public function testNoAmountRefundsTheRestAndOddPostsAreIgnored(): void
    {
        $this->api->json('POST /refunds', FakeApi::refund(['amount' => 1999, 'status' => 'pending']), 201);

        $this->panel()->submit($this->paid(), ['routable_refund_amount' => ['5'], 'routable_refund_reason' => ['x']]);

        $body = FakeApi::body($this->api->last());
        $this->assertArrayNotHasKey('amount', $body, 'the API refunds the rest');
        $this->assertArrayNotHasKey('zc_reason', $body['metadata']);
    }

    public function testARefusalReachesTheAdmin(): void
    {
        $this->expectException(RefundException::class);
        $this->expectExceptionMessage('This order has no paid payment to refund.');

        $this->panel()->submit($this->orderWithPayment(), ['routable_refund_amount' => '1']);
    }

    /**
     * @param array<string, string> $meta
     */
    private function waiting(array $meta = [], array $voucher = []): Order
    {
        $kept = Voucher::ofPayment(Payment::fromArray(VoucherTest::waitingJson($voucher)));
        $this->assertNotNull($kept);

        return $this->orderWithPayment('pay_1', 'requires_action', [OrderMeta::VOUCHER => $kept->json()] + $meta);
    }

    public function testAnUnpaidOrderShowsTheVoucherWithoutItsLink(): void
    {
        $html = $this->panel()->html($this->waiting(), self::FORM, '');

        $this->assertStringContainsString('Waiting for the customer to pay with Multibanco', $html);
        $this->assertStringContainsString('<li>Entity: 12345</li>', $html);
        $this->assertStringContainsString('<li>Reference: 123 456 789</li>', $html);
        $this->assertStringContainsString('<li>Amount: 49.99 EUR</li>', $html);
        $this->assertStringContainsString('<li>Pay by: 2026-12-16 10:00 UTC</li>', $html);
        $this->assertStringNotContainsString('/go/', $html, 'opening it would count as the customer opening it');
    }

    public function testAVoucherWithoutAnEntityShowsTheRest(): void
    {
        $html = $this->panel()->html($this->waiting([], ['entity' => null]), self::FORM, '');

        $this->assertStringContainsString('Reference: 123 456 789', $html);
        $this->assertStringNotContainsString('Entity', $html);
    }

    public function testAPaidOrFailedOrderShowsNoVoucher(): void
    {
        $this->assertStringNotContainsString('Waiting for the customer', $this->panel()->html($this->waiting([OrderMeta::PAID_BY => 'pay_1']), self::FORM, ''));
        $this->assertStringNotContainsString('Waiting for the customer', $this->panel()->html($this->waiting([OrderMeta::FAILED => 'yes']), self::FORM, ''));
    }
}
