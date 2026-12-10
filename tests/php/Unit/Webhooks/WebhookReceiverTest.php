<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Webhooks;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\ZenCart\Db\Schema;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\Refunds;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\Fakes\FakeUrls;
use Routable\ZenCart\Tests\TestCase;
use Routable\ZenCart\Vendor\Routable\Webhook;
use Routable\ZenCart\Webhooks\EventHandler;
use Routable\ZenCart\Webhooks\WebhookReceiver;

/**
 * Signed deliveries to the store's webhook address, through the receiver and the event handler over the fake API.
 */
final class WebhookReceiverTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';
    private const OURS = ['zc_order_id' => '1', 'zc_site' => FakeUrls::SITE];

    /**
     * @param array<string, string> $settings
     */
    private function receiver(array $settings = []): WebhookReceiver
    {
        $options = $this->settings($settings);
        $clients = $this->clients();
        $logger = $this->logger();
        $status = new StatusSync($clients, $this->locks(), $logger, $this->orders, $options, FakeUrls::SITE);
        $refunds = new Refunds($clients, $options, $this->locks(), $this->db, $logger, FakeUrls::SITE);

        return new WebhookReceiver($options, $logger, new EventHandler($status, $refunds, $logger, $this->orders, FakeUrls::SITE));
    }

    /**
     * @param array<string, mixed> $object
     * @param array<string, mixed> $override
     */
    private static function event(string $type, array $object, array $override = []): string
    {
        return (string) json_encode($override + [
            'id' => 'evt_1',
            'object' => 'event',
            'type' => $type,
            'created_at' => '2026-12-08T10:00:00Z',
            'livemode' => false,
            'data' => ['object' => $object],
        ]);
    }

    private static function sign(string $body, string $secret = self::SECRET, ?int $time = null): string
    {
        $time ??= time();

        return 't=' . $time . ',v1=' . Webhook::computeSignature($time, $body, $secret);
    }

    /**
     * Delivers a signed body.
     *
     * @param array<string, string> $settings
     * @return array{int, array<string, mixed>}
     */
    private function deliver(string $body, array $settings = []): array
    {
        return $this->receiver($settings)->receive($body, self::sign($body));
    }

    private static function succeeded(array $payment = []): string
    {
        return self::event('payment.succeeded', FakeApi::payment($payment + ['status' => 'succeeded']));
    }

    private function tracked(): Order
    {
        return $this->orderWithPayment('pay_1', 'requires_payment_method', [OrderMeta::INTEGRATION => 'redirect']);
    }

    private function logText(): string
    {
        return implode("\n", array_column($this->log->lines, 1));
    }

    private const RECEIVED = [200, ['received' => true]];

    // Signatures.

    public function testNoSigningSecretSavedRefusesEverything(): void
    {
        $body = self::succeeded();

        $answer = $this->receiver(['ROUTABLE_WEBHOOK_SECRET' => ''])->receive($body, self::sign($body));

        $this->assertSame([400, ['code' => 'invalid_signature']], $answer);
        $this->assertCount(1, $this->log->with('Webhook refused: no signing secret saved.'));
        $this->assertSame([], $this->api->requests);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badSignatures(): iterable
    {
        $body = self::succeeded();

        yield 'none' => [$body, ''];
        yield 'another secret' => [$body, self::sign($body, 'whsec_other')];
        yield 'too old' => [$body, self::sign($body, self::SECRET, time() - 3600)];
        yield 'another body' => [$body . ' ', self::sign($body)];
        yield 'not an event' => ['[1,2]', self::sign('[1,2]')];
        yield 'not JSON' => ['{', self::sign('{')];
    }

    #[DataProvider('badSignatures')]
    public function testABadSignatureOrBodyIsRefusedWithoutSayingWhy(string $body, string $signature): void
    {
        $order = $this->tracked();

        $this->assertSame([400, ['code' => 'invalid_signature']], $this->receiver()->receive($body, $signature));

        $this->assertSame([], $this->api->requests);
        $this->assertFalse(StatusSync::isPaid($this->fresh($order)));
    }

    // Payments.

    public function testAPaymentEventPaysItsOrderFromTheLatestState(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->tracked();

        // The event's own object is a snapshot: only the API's answer counts.
        $this->assertSame(self::RECEIVED, $this->deliver(self::event('payment.succeeded', FakeApi::payment(['status' => 'processing'] + ['metadata' => self::OURS]))));

        $paid = $this->fresh($order);
        $this->assertSame('pay_1', $paid->meta(OrderMeta::PAID_BY));
        $this->assertSame(self::PAID, $paid->statusId());
        $this->assertSame('evt_1', $paid->meta(OrderMeta::HANDLED_EVENTS));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function latePayments(): iterable
    {
        yield 'with its worth' => [['amount_received' => 4999], 'Routable payment pay_1 received 49.99 EUR after it was closed. This order is unchanged: ship it or refund the money with your payment provider.'];
        yield 'worth unknown' => [['amount_received' => null], 'Routable payment pay_1 received money after it was closed. This order is unchanged: ship it or refund the money with your payment provider.'];
    }

    /**
     * @param array<string, mixed> $late
     */
    #[DataProvider('latePayments')]
    public function testMoneyThatCameLateIsNotedOnce(array $late, string $note): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'requires_payment_method']));
        $order = $this->tracked();
        $status = $order->statusId();
        $body = self::event('payment.late_payment', FakeApi::payment(['currency' => 'EUR', 'attempts' => [['late_payment' => $late + ['received_at' => '2026-12-10T10:00:00Z']]]]));

        $this->deliver($body);
        $this->assertSame(self::RECEIVED, $this->deliver($body));

        $this->assertSame($status, $this->fresh($order)->statusId());
        $this->assertSame([$note], $this->notes($this->fresh($order)));
        $this->assertSame([], $this->notes($this->fresh($order), false));
    }

    public function testAnEventDeliveredTwiceIsAppliedOnce(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $this->tracked();

        $this->deliver(self::succeeded());
        $this->assertSame(self::RECEIVED, $this->deliver(self::succeeded(), ['MODULE_PAYMENT_ROUTABLE_LOG_WEBHOOKS' => 'True']));

        $this->assertCount(1, $this->api->requests);
        $this->assertCount(1, $this->log->with('reason=duplicate'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function notOurs(): iterable
    {
        yield 'another store on the account' => [['metadata' => ['zc_order_id' => '1', 'zc_site' => 'https://other.example/']]];
        yield 'no metadata of ours' => [['metadata' => ['woo_order_id' => '1', 'woo_site' => FakeUrls::SITE]]];
        yield 'no metadata' => [['metadata' => []]];
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('notOurs')]
    public function testAnEventOfAnotherStoreIsAcknowledgedWithNothingLogged(array $payment): void
    {
        $order = $this->tracked();

        $answer = $this->deliver(self::succeeded($payment), ['MODULE_PAYMENT_ROUTABLE_LOG_WEBHOOKS' => 'True', 'MODULE_PAYMENT_ROUTABLE_DEBUG_LOG' => 'True']);

        $this->assertSame(self::RECEIVED, $answer);
        $this->assertSame([], $this->api->requests);
        $this->assertSame([], $this->log->lines);
        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::HANDLED_EVENTS));
    }

    public function testAnEventOfTheOtherEnvironmentIsIgnored(): void
    {
        $order = $this->tracked();

        $this->assertSame(self::RECEIVED, $this->deliver(self::event('payment.succeeded', FakeApi::payment(['status' => 'succeeded']), ['livemode' => true])));

        $this->assertSame([], $this->api->requests);
        $this->assertFalse(StatusSync::isPaid($this->fresh($order)));
    }

    public function testAPaymentTheOrderNeverTrackedIsAdoptedWhenTheApiSaysItIsTheOrders(): void
    {
        $this->api->json('GET /payments/pay_7', FakeApi::payment(['id' => 'pay_7', 'status' => 'succeeded']));
        $order = $this->order();

        $this->assertSame(self::RECEIVED, $this->deliver(self::succeeded(['id' => 'pay_7'])));

        $paid = $this->fresh($order);
        $this->assertSame('pay_7', $paid->meta(OrderMeta::PAID_BY));
        $this->assertSame('pay_7', $paid->meta(OrderMeta::PAYMENT_ID));
    }

    public function testAnUntrackedPaymentTheApiSaysIsNotTheOrdersChangesNothing(): void
    {
        $this->api->json('GET /payments/pay_7', FakeApi::payment(['id' => 'pay_7', 'status' => 'succeeded', 'metadata' => ['zc_order_id' => '2', 'zc_site' => FakeUrls::SITE]]));
        $order = $this->order();

        $this->assertSame(self::RECEIVED, $this->deliver(self::succeeded(['id' => 'pay_7'])));

        $this->assertFalse(StatusSync::isPaid($this->fresh($order)));
    }

    /**
     * @return iterable<string, array{array<string, scalar>, string}>
     */
    public static function noOrder(): iterable
    {
        yield 'no such order' => [[], '99'];
        yield 'placed with another module' => [['payment_module_code' => 'cod'], '1'];
    }

    /**
     * @param array<string, scalar> $fields
     */
    #[DataProvider('noOrder')]
    public function testAnEventNamingNoOrderOfOursIsAWarning(array $fields, string $orderId): void
    {
        if ([] !== $fields) {
            $this->order($fields);
        }

        $answer = $this->deliver(self::succeeded(['metadata' => ['zc_order_id' => $orderId, 'zc_site' => FakeUrls::SITE]]));

        $this->assertSame(self::RECEIVED, $answer);
        $this->assertSame([], $this->api->requests);
        $this->assertCount(1, $this->log->with('Webhook event names an order that could not be found.'));
    }

    /**
     * @return iterable<string, array{callable(FakeApi): void, int, array<string, mixed>}>
     */
    public static function failures(): iterable
    {
        yield 'no answer: retried' => [static fn (FakeApi $api) => $api->unreachable('GET /payments/pay_1'), 500, ['code' => 'processing_failed']];
        yield '5xx: retried' => [static fn (FakeApi $api) => $api->serverError('GET /payments/pay_1'), 500, ['code' => 'processing_failed']];
        yield 'rate limited: retried' => [static fn (FakeApi $api) => $api->error('GET /payments/pay_1', 429, 'rate_limit_error', 'rate_limited'), 500, ['code' => 'processing_failed']];
        yield 'refused: acknowledged' => [static fn (FakeApi $api) => $api->error('GET /payments/pay_1', 404, 'invalid_request_error', 'resource_missing'), 200, ['received' => true]];
    }

    /**
     * @param callable(FakeApi): void $failure
     * @param array<string, mixed>   $body
     */
    #[DataProvider('failures')]
    public function testAnApiFailureIsRetriedOrAcknowledgedAndNeverMarkedHandled(callable $failure, int $status, array $body): void
    {
        $failure($this->api);
        $order = $this->tracked();

        $this->assertSame([$status, $body], $this->deliver(self::succeeded()));

        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::HANDLED_EVENTS));
        $this->assertStringNotContainsString('sk_test_leak', $this->logText());
    }

    public function testAnApprovalLeftUndoneIsRetriedAsBusyThenApplied(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->tracked();
        $this->db->insertIgnore(Schema::LOCKS, ['lock_name' => 'status_1', 'expires_at' => time() + 60]);

        $this->assertSame([409, ['code' => 'order_busy']], $this->deliver(self::succeeded()));
        $this->assertFalse(StatusSync::isPaid($this->fresh($order)));

        $this->db->execute('DELETE FROM ' . $this->db->table(Schema::LOCKS));
        $this->assertSame(self::RECEIVED, $this->deliver(self::succeeded()));
        $this->assertTrue(StatusSync::isPaid($this->fresh($order)));
    }

    public function testNotConnectedIsAcknowledged(): void
    {
        $this->tracked();

        $this->assertSame(self::RECEIVED, $this->deliver(self::succeeded(), ['ROUTABLE_SECRET_KEY' => '']));
        $this->assertCount(1, $this->log->with('Webhook event not applied.'));
    }

    // Refunds and disputes.

    public function testARefundMadeInTheStoreIsFollowed(): void
    {
        $this->api->json('POST /refunds', FakeApi::refund(), 201);
        $this->api->json('GET /refunds/re_1', FakeApi::refund(['status' => 'succeeded']));
        $order = $this->orderWithPayment('pay_1', 'succeeded', [OrderMeta::PAID_BY => 'pay_1']);
        (new Refunds($this->clients(), $this->settings(), $this->locks(), $this->db, $this->logger(), FakeUrls::SITE))->refund($order, '5.00', '');

        $this->assertSame(self::RECEIVED, $this->deliver(self::event('refund.succeeded', FakeApi::refund(['metadata' => self::OURS + ['zc_refund_row' => '1']]))));

        $this->assertSame('succeeded', $this->db->value('SELECT status FROM ' . $this->db->table(Schema::REFUNDS)));
    }

    public function testARefundMadeElsewhereIsFoundByItsPayment(): void
    {
        $this->api->json('GET /refunds/re_1', FakeApi::refund(['status' => 'succeeded', 'metadata' => []]));
        $order = $this->orderWithPayment('pay_1', 'succeeded', [OrderMeta::PAID_BY => 'pay_1']);

        $this->assertSame(self::RECEIVED, $this->deliver(self::event('refund.succeeded', FakeApi::refund(['metadata' => []]))));

        $this->assertSame(['Routable refund re_1 of 5.00 EUR was made outside Zen Cart.'], $this->notes($this->fresh($order)));
    }

    public function testARefundOfAPaymentNotHereIsSkippedSilently(): void
    {
        $answer = $this->deliver(self::event('refund.succeeded', FakeApi::refund(['payment_id' => 'pay_9', 'metadata' => []])), ['MODULE_PAYMENT_ROUTABLE_LOG_WEBHOOKS' => 'True']);

        $this->assertSame(self::RECEIVED, $answer);
        $this->assertSame([], $this->api->requests);
        $this->assertSame([], $this->log->lines);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function disputes(): iterable
    {
        yield 'opened' => ['dispute.opened', ["A dispute was opened on this payment. Respond in your acquirer's dashboard."]];
        yield 'won' => ['dispute.won', ['The dispute on this payment was won.']];
        yield 'lost' => ['dispute.lost', ['The dispute on this payment was lost.']];
        yield 'another stage' => ['dispute.updated', []];
    }

    /**
     * @param list<string> $notes
     */
    #[DataProvider('disputes')]
    public function testADisputeIsANoteOnlyAndTheStatusStays(string $type, array $notes): void
    {
        $order = $this->orderWithPayment('pay_1', 'succeeded', [OrderMeta::PAID_BY => 'pay_1']);

        $this->assertSame(self::RECEIVED, $this->deliver(self::event($type, ['id' => 'dp_1', 'object' => 'dispute', 'payment_id' => 'pay_1'])));

        $this->assertSame($notes, $this->notes($this->fresh($order)));
        $this->assertSame(self::PENDING, $this->fresh($order)->statusId());
        $this->assertSame([], $this->api->requests);
    }

    public function testAnotherKindOfEventIsIgnored(): void
    {
        $this->tracked();

        $this->assertSame(self::RECEIVED, $this->deliver(self::event('customer.created', ['id' => 'cus_1', 'object' => 'customer', 'metadata' => self::OURS])));

        $this->assertSame([], $this->api->requests);
    }

    // The webhook log.

    public function testWithWebhookLoggingOnADeliveryIsTracedWithoutItsBody(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded', 'client_secret' => 'cs_secret']));
        $this->tracked();

        $this->deliver(self::succeeded(['client_secret' => 'cs_secret']), ['MODULE_PAYMENT_ROUTABLE_LOG_WEBHOOKS' => 'True']);

        foreach (['event=webhook_received', 'event=webhook_signature result=valid', 'event=webhook_outcome outcome=applied', 'event_id=evt_1', 'payment_id=pay_1'] as $line) {
            $this->assertNotSame([], $this->log->with($line), $line);
        }
        foreach (['cs_secret', 'shop.example', 'zc_site', self::SECRET] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $this->logText());
        }
    }

    public function testWithWebhookLoggingOffOnlyProblemsAreLogged(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $this->tracked();

        $this->deliver(self::succeeded());

        $this->assertSame([], $this->log->with('event=webhook_'));
    }
}
