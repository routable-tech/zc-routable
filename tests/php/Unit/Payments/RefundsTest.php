<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Payments;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\ZenCart\Db\Schema;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Payments\OrderBusyException;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\RefundException;
use Routable\ZenCart\Payments\Refunds;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\Fakes\FakeUrls;
use Routable\ZenCart\Tests\TestCase;
use Routable\ZenCart\Vendor\Routable\Resource\Refund;

/**
 * Order 1 of 19.99 EUR, paid by pay_1.
 */
final class RefundsTest extends TestCase
{
    private function refunds(array $settings = []): Refunds
    {
        $this->settings($settings);

        return new Refunds($this->clients(), $this->settings(), $this->locks(), $this->db, $this->logger(), FakeUrls::SITE);
    }

    private function paid(): Order
    {
        return $this->orderWithPayment('pay_1', 'succeeded', [OrderMeta::PAID_BY => 'pay_1']);
    }

    /**
     * @param array<string, mixed> $override
     */
    private static function refund(array $override = []): Refund
    {
        return Refund::fromArray(FakeApi::refund($override));
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function rows(): array
    {
        $rows = $this->db->select('SELECT refund_row, orders_id, refund_id, amount, currency, status, reason FROM ' . $this->db->table(Schema::REFUNDS) . ' ORDER BY refund_row');

        // As Zen Cart reads them: text.
        return array_map(static fn (array $row): array => array_map(static fn (mixed $v): ?string => null === $v ? null : (string) $v, $row), $rows);
    }

    private function refuse(string $message, callable $work): void
    {
        try {
            $work();
            $this->fail('No refusal.');
        } catch (RefundException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    // Sending.

    public function testARefundIsSentForThePaymentThatPaidTheOrder(): void
    {
        $this->api->json('POST /refunds', FakeApi::refund(), 201);
        $order = $this->paid();

        $this->refunds()->refund($order, '5.00', '  Damaged <b>mug</b> ');

        $request = $this->api->last();
        $this->assertSame(
            [
                'payment_id' => 'pay_1',
                'amount' => 500,
                'metadata' => ['zc_order_id' => '1', 'zc_site' => FakeUrls::SITE, 'zc_refund_row' => '1', 'zc_reason' => 'Damaged mug'],
            ],
            FakeApi::body($request)
        );
        $this->assertSame('zc-' . self::INSTALL . '-1-refund-1', $request->header('Idempotency-Key'));
        $this->assertSame([['refund_row' => '1', 'orders_id' => '1', 'refund_id' => 're_1', 'amount' => '500', 'currency' => 'EUR', 'status' => 'pending', 'reason' => 'Damaged mug']], $this->rows());
        $this->assertSame(['Routable refund re_1 of 5.00 EUR requested.'], $this->notes($this->fresh($order)));
        $this->assertSame(self::PENDING, $this->fresh($order)->statusId(), 'a refund asked for changes no status');
    }

    public function testNoAmountRefundsTheRest(): void
    {
        $this->api->json('POST /refunds', FakeApi::refund(['amount' => 1999]), 201);

        $this->refunds()->refund($this->paid(), '', '');

        $this->assertSame(['payment_id' => 'pay_1', 'metadata' => ['zc_order_id' => '1', 'zc_site' => FakeUrls::SITE, 'zc_refund_row' => '1']], FakeApi::body($this->api->last()));
        $this->assertSame('1999', $this->rows()[0]['amount']);
    }

    public function testALongReasonIsCut(): void
    {
        $this->api->json('POST /refunds', FakeApi::refund(), 201);

        $this->refunds()->refund($this->paid(), '5', str_repeat('x', 600));

        $this->assertSame(500, mb_strlen(FakeApi::body($this->api->last())['metadata']['zc_reason']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badAmounts(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'words' => ['five'];
        yield 'less than a cent' => ['0.001'];
    }

    #[DataProvider('badAmounts')]
    public function testABadAmountIsRefusedWithoutACall(string $amount): void
    {
        $this->refuse('Enter an amount to refund.', fn () => $this->refunds()->refund($this->paid(), $amount, ''));

        $this->assertSame([], $this->api->requests);
        $this->assertSame([], $this->rows());
    }

    public function testAnUnpaidOrderHasNothingToRefund(): void
    {
        $this->refuse('This order has no paid payment to refund.', fn () => $this->refunds()->refund($this->orderWithPayment(), '5', ''));

        $this->assertSame([], $this->api->requests);
    }

    public function testNotConnectedIsRefused(): void
    {
        $this->refuse('Connect your Routable account first.', fn () => $this->refunds(['ROUTABLE_SECRET_KEY' => ''])->refund($this->paid(), '5', ''));
    }

    public function testALostAnswerIsSentAgainUnderTheSameKey(): void
    {
        $this->api->unreachable('POST /refunds')->unreachable('POST /refunds')->unreachable('POST /refunds');
        $this->api->json('POST /refunds', FakeApi::refund(), 201);
        $order = $this->paid();

        $this->refuse('The refund could not be sent to Routable. Please try again.', fn () => $this->refunds()->refund($order, '5.00', ''));
        $this->assertSame('sending', $this->rows()[0]['status']);

        $this->refunds()->refund($this->fresh($order), '5.00', '');

        $keys = array_unique(array_map(static fn ($r): string => (string) $r->header('Idempotency-Key'), $this->api->to('POST /refunds')));
        $this->assertSame(['zc-' . self::INSTALL . '-1-refund-1'], array_values($keys));
        $this->assertCount(1, $this->rows());
        $this->assertSame('re_1', $this->rows()[0]['refund_id']);
    }

    public function testAnotherAmountAfterALostAnswerIsANewRefund(): void
    {
        $this->api->unreachable('POST /refunds')->unreachable('POST /refunds')->unreachable('POST /refunds');
        $this->api->json('POST /refunds', FakeApi::refund(['id' => 're_2', 'amount' => 700]), 201);
        $order = $this->paid();
        $this->refuse('The refund could not be sent to Routable. Please try again.', fn () => $this->refunds()->refund($order, '5.00', ''));

        $this->refunds()->refund($this->fresh($order), '7.00', '');

        $this->assertSame('zc-' . self::INSTALL . '-1-refund-2', $this->api->last()->header('Idempotency-Key'));
        $this->assertSame(['sending', 'pending'], array_column($this->rows(), 'status'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'already refunded' => ['payment_already_refunded', 'Nothing is left to refund on this payment.'];
        yield 'not refundable yet' => ['payment_unexpected_state', 'This payment cannot be refunded yet.'];
        yield 'anything else' => ['invalid_request', 'The refund could not be sent to Routable. Please try again.'];
    }

    #[DataProvider('refusals')]
    public function testARefusalIsAMessageAndItsRowIsNeverSentAgain(string $code, string $message): void
    {
        $this->api->error('POST /refunds', 422, 'invalid_request_error', $code);
        $this->api->json('POST /refunds', FakeApi::refund(), 201);
        $order = $this->paid();

        $this->refuse($message, fn () => $this->refunds()->refund($order, '5.00', ''));
        $this->assertSame('refused', $this->rows()[0]['status']);
        $this->assertNotSame([], $this->log->with('Refund not sent.'));
        $this->assertStringNotContainsString('sk_test_leak', implode("\n", array_column($this->log->lines, 1)));

        $this->refunds()->refund($this->fresh($order), '5.00', '');
        $this->assertSame('zc-' . self::INSTALL . '-1-refund-2', $this->api->last()->header('Idempotency-Key'));
    }

    /**
     * @return iterable<string, array{int, list<array<string, mixed>>, string}>
     */
    public static function tooLarge(): iterable
    {
        yield 'some left' => [1500, [], 'No more than 4.99 EUR can be refunded on this payment.'];
        yield 'pending refunds count' => [1000, [FakeApi::refund(['id' => 're_9', 'amount' => 999])], 'Nothing is left to refund on this payment.'];
        yield 'none left' => [1999, [], 'Nothing is left to refund on this payment.'];
    }

    /**
     * @param list<array<string, mixed>> $pending
     */
    #[DataProvider('tooLarge')]
    public function testTooLargeSaysWhatIsLeft(int $refunded, array $pending, string $message): void
    {
        $this->api->error('POST /refunds', 422, 'invalid_request_error', 'amount_too_large');
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'partially_refunded', 'amount_captured' => 1999, 'amount_refunded' => $refunded]));
        $this->api->json('GET /refunds', FakeApi::page($pending));

        $this->refuse($message, fn () => $this->refunds()->refund($this->paid(), '19.99', ''));
    }

    public function testTooLargeWhenWhatIsLeftCannotBeReadIsPlain(): void
    {
        $this->api->error('POST /refunds', 422, 'invalid_request_error', 'amount_too_large');

        $this->refuse('This amount is more than is left to refund.', fn () => $this->refunds()->refund($this->paid(), '19.99', ''));
    }

    // Results.

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function results(): iterable
    {
        yield 'succeeded' => [['status' => 'succeeded'], 'Routable refund re_1 of 5.00 EUR succeeded.'];
        yield 'failed' => [['status' => 'failed', 'failure_code' => 'declined'], 'Routable refund re_1 of 5.00 EUR failed (declined). The money was not returned.'];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('results')]
    public function testAResultIsNotedOnce(array $fields, string $note): void
    {
        $this->api->json('POST /refunds', FakeApi::refund(), 201);
        $order = $this->paid();
        $this->refunds()->refund($order, '5.00', '');

        $this->refunds()->apply($this->fresh($order), self::refund($fields));
        $this->refunds()->apply($this->fresh($order), self::refund($fields));

        $this->assertSame(['Routable refund re_1 of 5.00 EUR requested.', $note], $this->notes($this->fresh($order)));
        $this->assertSame($fields['status'], $this->rows()[0]['status']);
        $this->assertSame(self::PENDING, $this->fresh($order)->statusId(), 'part of the order: no status change');
    }

    public function testAFailureIsAWarningLine(): void
    {
        $this->api->json('POST /refunds', FakeApi::refund(), 201);
        $order = $this->paid();
        $this->refunds()->refund($order, '5.00', '');

        $this->refunds()->apply($this->fresh($order), self::refund(['status' => 'failed', 'failure_code' => 'declined']));

        $this->assertCount(1, $this->log->with('Refund failed.'));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function wholeRefunds(): iterable
    {
        yield 'a refunded status set: the order moves to it' => [(string) self::REFUNDED, self::REFUNDED];
        yield 'none set: the status stays' => ['0', self::PENDING];
    }

    #[DataProvider('wholeRefunds')]
    public function testTheWholeOrderRefundedMovesItToTheRefundedStatus(string $setting, int $status): void
    {
        $this->api->json('POST /refunds', FakeApi::refund(['amount' => 999]), 201);
        $this->api->json('POST /refunds', FakeApi::refund(['id' => 're_2', 'amount' => 1000]), 201);
        $refunds = $this->refunds(['MODULE_PAYMENT_ROUTABLE_REFUNDED_STATUS_ID' => $setting]);
        $order = $this->paid();
        $refunds->refund($order, '9.99', '');
        $refunds->refund($this->fresh($order), '10.00', '');

        $refunds->apply($this->fresh($order), self::refund(['amount' => 999, 'status' => 'succeeded']));
        $this->assertSame(self::PENDING, $this->fresh($order)->statusId(), 'part refunded');
        $refunds->apply($this->fresh($order), self::refund(['id' => 're_2', 'amount' => 1000, 'status' => 'succeeded']));

        $this->assertSame($status, $this->fresh($order)->statusId());
    }

    public function testAWebhookBeforeTheAnswerFindsItsRowByMetadata(): void
    {
        $this->api->unreachable('POST /refunds')->unreachable('POST /refunds')->unreachable('POST /refunds');
        $order = $this->paid();
        $this->refuse('The refund could not be sent to Routable. Please try again.', fn () => $this->refunds()->refund($order, '5.00', ''));
        $metadata = ['zc_order_id' => '1', 'zc_site' => FakeUrls::SITE, 'zc_refund_row' => '1'];

        $this->refunds()->apply($this->fresh($order), self::refund(['status' => 'succeeded', 'metadata' => $metadata]));

        $this->assertSame([['refund_row' => '1', 'orders_id' => '1', 'refund_id' => 're_1', 'amount' => '500', 'currency' => 'EUR', 'status' => 'succeeded', 'reason' => '']], $this->rows());
        $this->assertSame(['Routable refund re_1 of 5.00 EUR succeeded.'], $this->notes($this->fresh($order)));
    }

    public function testMetadataNamingAnotherOrdersRowFindsNothing(): void
    {
        $this->db->insertIgnore(Schema::REFUNDS, ['orders_id' => 2, 'amount' => 500, 'currency' => 'EUR', 'status' => 'sending', 'reason' => '', 'created_at' => time()]);
        $order = $this->paid();

        $this->refunds()->apply($order, self::refund(['status' => 'pending', 'metadata' => ['zc_order_id' => '1', 'zc_site' => FakeUrls::SITE, 'zc_refund_row' => '1']]));

        $this->assertNull($this->rows()[0]['refund_id']);
    }

    // Webhooks.

    public function testARefundOfAnotherPaymentIsLeftAlone(): void
    {
        $this->api->json('GET /refunds/re_1', FakeApi::refund(['payment_id' => 'pay_9', 'status' => 'succeeded']));
        $order = $this->paid();

        $this->assertSame('not_this_order', $this->refunds()->sync($order, 're_1'));

        $this->assertSame([], $this->rows());
        $this->assertSame([], $this->notes($this->fresh($order)));
    }

    public function testARefundOfAnEarlierPaymentNeverCountsAgainstTheOrder(): void
    {
        $this->api->json('GET /refunds/re_1', FakeApi::refund(['payment_id' => 'pay_0', 'status' => 'succeeded', 'amount' => 1999]));
        $order = $this->orderWithPayment('pay_1', 'succeeded', [OrderMeta::PAID_BY => 'pay_1', OrderMeta::CANCELED_PAYMENTS => 'pay_0']);

        $this->assertSame('not_this_order', $this->refunds()->sync($order, 're_1'));
        $this->assertSame(self::PENDING, $this->fresh($order)->statusId());
    }

    public function testARefundMadeOutsideTheStoreIsRecordedOnce(): void
    {
        $this->api->json('GET /refunds/re_1', FakeApi::refund(['status' => 'succeeded', 'metadata' => []]));
        $order = $this->paid();

        $this->assertSame('', $this->refunds()->sync($order, 're_1'));
        $this->assertSame('', $this->refunds()->sync($this->fresh($order), 're_1'));

        $this->assertSame([['refund_row' => '1', 'orders_id' => '1', 'refund_id' => 're_1', 'amount' => '500', 'currency' => 'EUR', 'status' => 'succeeded', 'reason' => '']], $this->rows());
        $this->assertSame(['Routable refund re_1 of 5.00 EUR was made outside Zen Cart.'], $this->notes($this->fresh($order)));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM ' . $this->db->table(Schema::LOCKS)));
    }

    public function testAWholeRefundMadeOutsideTheStoreMovesTheOrderToRefunded(): void
    {
        $this->api->json('GET /refunds/re_1', FakeApi::refund(['status' => 'succeeded', 'amount' => 1999, 'metadata' => []]));
        $order = $this->paid();

        $this->refunds()->sync($order, 're_1');

        $this->assertSame(self::REFUNDED, $this->fresh($order)->statusId());
    }

    public function testAPendingRefundMadeOutsideTheStoreWaitsForItsResult(): void
    {
        $this->api->json('GET /refunds/re_1', FakeApi::refund(['metadata' => []]));
        $order = $this->paid();

        $this->assertSame('', $this->refunds()->sync($order, 're_1'));

        $this->assertSame([], $this->rows());
        $this->assertSame([], $this->notes($this->fresh($order)));
    }

    public function testARefundMadeOutsideInAnotherCurrencyIsOnlyNoted(): void
    {
        $this->api->json('GET /refunds/re_1', FakeApi::refund(['status' => 'succeeded', 'currency' => 'USD', 'metadata' => []]));
        $order = $this->paid();

        $this->refunds()->sync($order, 're_1');

        $this->assertSame([], $this->rows());
        $this->assertSame(['Routable refund re_1 of 5.00 USD was made outside Zen Cart and was not recorded on this order.'], $this->notes($this->fresh($order)));
    }

    public function testARefundMadeOutsideWhileTheOrderIsBusyIsRetried(): void
    {
        $this->api->json('GET /refunds/re_1', FakeApi::refund(['status' => 'succeeded', 'metadata' => []]));
        $this->db->insertIgnore(Schema::LOCKS, ['lock_name' => 'status_1', 'expires_at' => time() + 60]);

        $this->expectException(OrderBusyException::class);

        $this->refunds()->sync($this->paid(), 're_1');
    }

    // The admin's view.

    public function testWhatIsLeftToRefundCountsSucceededAndPendingRefunds(): void
    {
        $this->api->json('POST /refunds', FakeApi::refund(['amount' => 500]), 201);
        $this->api->json('POST /refunds', FakeApi::refund(['id' => 're_2', 'amount' => 300]), 201);
        $this->api->json('POST /refunds', FakeApi::refund(['id' => 're_3', 'amount' => 200]), 201);
        $refunds = $this->refunds();
        $order = $this->paid();
        foreach (['5.00', '3.00', '2.00'] as $amount) {
            $refunds->refund($this->fresh($order), $amount, '');
        }
        $refunds->apply($this->fresh($order), self::refund(['id' => 're_2', 'amount' => 300, 'status' => 'failed']));

        $this->assertSame(1999 - 500 - 200, $refunds->leftToRefund($this->fresh($order)));
        $this->assertSame(['re_3', 're_2', 're_1'], array_column($refunds->list($this->fresh($order)), 'refund_id'), 'newest first');
    }
}
