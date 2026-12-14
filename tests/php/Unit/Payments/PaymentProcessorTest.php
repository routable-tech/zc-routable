<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Payments;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\ZenCart\Api\ClientFactory;
use Routable\ZenCart\Db\Schema;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Payments\Customers;
use Routable\ZenCart\Payments\Items;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\PaymentException;
use Routable\ZenCart\Payments\PaymentProcessor;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Support\LogContext;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\Fakes\FakeUrls;
use Routable\ZenCart\Tests\TestCase;
use Routable\ZenCart\Vendor\Routable\Http\Request;

/**
 * Order 1 of 19.99 EUR, placed by signed-in shopper 5 (Ada Lovelace, Berlin), awaiting payment.
 */
final class PaymentProcessorTest extends TestCase
{
    private const TOKEN = 'otok_abcdefghijklmnopqrstuvwx';
    private const NEW_TOKEN = 'otok_zyxwvutsrqponmlkjihgfedc';
    private const KEY = 'zc-' . self::INSTALL . '-1-' . self::TOKEN;
    private const CHECKOUT_URL = 'https://pay.example.com/p/pay_1#cs_secret';
    private const RETURN_URL = FakeUrls::SITE . 'index.php?main_page=routable_order&step=return&order=1';
    private const PAY_URL = FakeUrls::SITE . 'index.php?main_page=routable_order&step=pay&order=1';
    private const SUCCESS_URL = FakeUrls::SITE . 'index.php?main_page=checkout_success';
    private const CUSTOMER = 'cus_7Lp3xR8kN2vQ5wTy';
    private const NEW_CUSTOMER = 'cus_9Qw2eR4tY6uI8oP0';
    private const SECOND_PAID = ['id' => 'pay_2', 'status' => 'succeeded'];
    private const ADDRESS = ['line1' => '1 Main St', 'city' => 'Berlin', 'postal_code' => '10115', 'country' => 'DE'];

    /**
     * @param array<string, string> $settings Changes by configuration key.
     */
    private function processor(array $settings = [], string $language = 'en'): PaymentProcessor
    {
        $options = $this->settings($settings);
        $clients = $this->clients();
        $logger = $this->logger();
        $status = new StatusSync($clients, $this->locks(), $logger, $this->orders, $options, FakeUrls::SITE);

        return new PaymentProcessor($options, $clients, $this->locks(), $status, $this->urls, $logger, new Customers($options, $this->db, FakeUrls::SITE), $language);
    }

    /**
     * Card fields settings.
     *
     * @param array<string, string> $changes
     * @return array<string, string>
     */
    private static function inline(array $changes = []): array
    {
        return $changes + ['MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline'];
    }

    /**
     * A payment page payment as created.
     *
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function hosted(array $override = []): array
    {
        return FakeApi::payment($override + [
            'client_secret' => 'cs_secret',
            'checkout' => ['url' => self::CHECKOUT_URL, 'return_url' => self::RETURN_URL, 'expires_at' => '2026-12-08T10:05:00Z'],
        ]);
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function action(string $url, array $override = []): array
    {
        return FakeApi::payment($override + [
            'status' => 'requires_action',
            'next_action' => ['type' => 'three_d_secure', 'url' => $url, 'expires_at' => '2026-12-08T10:15:00Z'],
        ]);
    }

    /**
     * @return list<Request>
     */
    private function creates(): array
    {
        return $this->api->to('POST /payments');
    }

    /**
     * @return array<string, mixed>
     */
    private function lastBody(): array
    {
        $creates = $this->creates();

        return FakeApi::body($creates[count($creates) - 1]);
    }

    private function lastKey(): string
    {
        $creates = $this->creates();

        return (string) $creates[count($creates) - 1]->header('Idempotency-Key');
    }

    /**
     * @return list<string>
     */
    private function keysSent(): array
    {
        return array_map(static fn (Request $r): string => (string) $r->header('Idempotency-Key'), $this->creates());
    }

    /**
     * @return list<mixed>
     */
    private function customersSent(): array
    {
        return array_map(static fn (Request $r): mixed => FakeApi::body($r)['customer'] ?? null, $this->creates());
    }

    private function logText(): string
    {
        return implode("\n", array_column($this->log->lines, 1));
    }

    private function locksHeld(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM ' . $this->db->table(Schema::LOCKS));
    }

    private function holdLock(): void
    {
        $this->db->insertIgnore(Schema::LOCKS, ['lock_name' => 'order_1', 'expires_at' => time() + 60]);
    }

    /**
     * A guest's order: no shopper account.
     */
    private function guestOrder(): Order
    {
        return $this->order(['customers_id' => 0]);
    }

    /**
     * An order whose open payment page payment was made for a total.
     */
    private function openHosted(string $fingerprint = '1999:EUR', string $status = 'requires_payment_method'): Order
    {
        return $this->orderWithPayment('pay_1', $status, [
            OrderMeta::PAYMENT_FINGERPRINT => $fingerprint,
            OrderMeta::ATTEMPT => '1',
            OrderMeta::INTEGRATION => 'redirect',
        ]);
    }

    /**
     * What a signed-in shopper's first payment sends.
     *
     * @return array<string, mixed>
     */
    private static function details(): array
    {
        return [
            'create' => true,
            'email' => 'ada@example.com',
            'name' => 'Ada Lovelace',
            'phone' => '+44 20 7946 0000',
            'metadata' => ['zc_customer_id' => '5', 'zc_site' => FakeUrls::SITE],
        ];
    }

    /**
     * What a guest's payment sends.
     *
     * @return array<string, mixed>
     */
    private static function notKept(): array
    {
        return ['create' => false, 'email' => 'ada@example.com', 'name' => 'Ada Lovelace', 'phone' => '+44 20 7946 0000'];
    }

    private function saveCustomer(string $id): void
    {
        $this->db->insertIgnore(Schema::CUSTOMERS, ['customers_id' => 5, 'account_key' => 'acct_1_test', 'customer_ref' => $id]);
    }

    private function savedCustomer(): ?string
    {
        return $this->db->value('SELECT customer_ref FROM ' . $this->db->table(Schema::CUSTOMERS) . ' WHERE customers_id = 5');
    }

    private function setTotal(Order $order, string $total): Order
    {
        $this->db->execute('UPDATE orders SET order_total = ? WHERE orders_id = ?', [$total, $order->id()]);

        return $this->fresh($order);
    }

    private function isPaid(Order $order): bool
    {
        $fresh = $this->fresh($order);

        return StatusSync::isPaid($fresh) && self::PAID === $fresh->statusId();
    }

    private function noteText(Order $order): string
    {
        return implode("\n", $this->notes($this->fresh($order)));
    }

    /**
     * @return array<string, mixed>
     */
    private function pending(Order $order): array
    {
        $pending = json_decode($this->fresh($order)->meta(OrderMeta::PENDING_REQUEST), true);

        return is_array($pending) ? $pending : [];
    }

    /**
     * Pays with the card fields and expects "could not be processed".
     */
    private function payAndFail(Order $order, string $token = self::TOKEN): void
    {
        try {
            $this->processor(self::inline())->process($order, $token);
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('Your payment could not be processed. Please try again.', $e->getMessage());
        }
    }

    /**
     * @param list<string> $forbidden
     */
    private function assertLogLeavesOut(array $forbidden): void
    {
        foreach ($forbidden as $text) {
            $this->assertStringNotContainsString($text, $this->logText());
        }
    }

    // The payment page.

    public function testRedirectCreatesAPaymentPagePaymentAndSendsTheShopperToIt(): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);
        $order = $this->guestOrder();

        $this->assertSame(self::CHECKOUT_URL, $this->processor()->process($order));

        $this->assertSame(
            [
                'amount' => 1999,
                'currency' => 'EUR',
                'return_url' => self::RETURN_URL,
                'description' => 'Order 1',
                'metadata' => ['zc_order_id' => '1', 'zc_site' => FakeUrls::SITE],
                'billing_address' => self::ADDRESS,
                'cancel_url' => self::PAY_URL,
                'locale' => 'en',
                'customer' => self::notKept(),
            ],
            $this->lastBody()
        );
        $this->assertSame('zc-' . self::INSTALL . '-1-r1', $this->lastKey());
        $saved = $this->fresh($order);
        $this->assertSame('pay_1', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame('requires_payment_method', $saved->meta(OrderMeta::PAYMENT_STATUS));
        $this->assertSame('zc-' . self::INSTALL . '-1-r1', $saved->meta(OrderMeta::IDEMPOTENCY_KEY));
        $this->assertSame('1999:EUR', $saved->meta(OrderMeta::PAYMENT_FINGERPRINT));
        $this->assertSame('1', $saved->meta(OrderMeta::ATTEMPT));
        $this->assertSame('redirect', $saved->meta(OrderMeta::INTEGRATION));
        $this->assertSame('no', $saved->meta(OrderMeta::LIVEMODE));
        $this->assertSame(self::PENDING, $saved->statusId());
        $this->assertSame(['Routable payment pay_1 started.'], $this->notes($saved));
        $this->assertSame([], $this->notes($saved, false), 'the shopper sees no note');
        $this->assertSame(0, $this->locksHeld());
        $this->assertLogLeavesOut(['cs_secret']);
    }

    public function testATotalInTheStoresCurrencyIsChargedInTheShoppersOwn(): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);

        $this->processor()->process($this->order(['currency' => 'GBP', 'currency_value' => 0.85, 'order_total' => '20.00']));

        $this->assertSame([1700, 'GBP'], [$this->lastBody()['amount'], $this->lastBody()['currency']]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function languages(): iterable
    {
        yield 'chosen in the settings' => ['fr', 'en', 'fr'];
        yield "the shopper's by default" => ['', 'pt_BR', 'pt'];
        yield 'one not offered is English' => ['', 'de', 'en'];
    }

    #[DataProvider('languages')]
    public function testRedirectSendsTheLanguage(string $setting, string $shopper, string $want): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);

        $this->processor(['MODULE_PAYMENT_ROUTABLE_CHECKOUT_LANGUAGE' => $setting], $shopper)->process($this->order());

        $this->assertSame($want, $this->lastBody()['locale']);
    }

    public function testRedirectSendsTheRoutingProfileAndCheckoutBrandWhenSet(): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);

        $this->processor(['ROUTABLE_ROUTING_PROFILE' => 'rp_1', 'ROUTABLE_CHECKOUT_BRAND' => 'cb_1'])->process($this->order());

        $this->assertSame(['rp_1', 'cb_1'], [$this->lastBody()['routing_profile'], $this->lastBody()['checkout_brand']]);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function methods(): iterable
    {
        yield 'the page chooses' => ['', null];
        yield 'card' => ['card', 'card'];
        yield 'a method' => ['ideal', 'ideal'];
        yield 'not a method' => ['bitcoin', null];
    }

    #[DataProvider('methods')]
    public function testRedirectSendsTheMethodPicked(string $method, ?string $want): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);
        $order = $this->order();

        $this->processor()->process($order, '', $method);

        $this->assertSame($want, $this->lastBody()['payment_method'] ?? null);
        $this->assertSame($method, $this->fresh($order)->meta(OrderMeta::METHOD));
    }

    public function testAMethodGoesToThePaymentPageEvenWithCardFields(): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);

        $this->assertSame(self::CHECKOUT_URL, $this->processor(self::inline())->process($this->order(), '', 'klarna'));
        $this->assertSame('klarna', $this->lastBody()['payment_method']);
    }

    /** Methods are listed and none takes the currency: no card fields were shown, so none are asked for. */
    public function testListedMethodsWithNoneToPickGoToThePaymentPage(): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);
        $settings = self::inline() + ['MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose', 'MODULE_PAYMENT_ROUTABLE_METHODS' => 'kakao_pay'];

        $this->assertSame(self::CHECKOUT_URL, $this->processor($settings)->process($this->order()));
        $this->assertArrayNotHasKey('payment_method', $this->lastBody());
    }

    public function testAnotherMethodPickedSinceMakesANewPayment(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment());
        $this->api->json('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']), 202);
        $this->api->json('POST /payments', self::hosted(['id' => 'pay_2']), 201);
        $order = $this->openHosted();

        $this->processor()->process($order, '', 'ideal');

        $this->assertCount(1, $this->api->to('POST /payments/pay_1/cancel'));
        $this->assertSame('zc-' . self::INSTALL . '-1-r2', $this->lastKey());
    }

    /**
     * An order snapshot that adds up to 19.99.
     */
    private function orderWithLines(): Order
    {
        $order = $this->order();
        $snapshot = Items::snapshot(
            [['name' => 'Mug', 'model' => 'MUG-1', 'qty' => 1, 'final_price' => '19.99', 'tax' => 0, 'onetime_charges' => 0]],
            [['code' => 'ot_subtotal', 'title' => 'Sub-Total:', 'value' => '19.99'], ['code' => 'ot_total', 'title' => 'Total:', 'value' => '19.99']],
            []
        );
        $order->setMeta(OrderMeta::SNAPSHOT, (string) json_encode($snapshot));
        $order->save();

        return $this->fresh($order);
    }

    public function testItemsAreSentWhenOnAndExact(): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);

        $this->processor()->process($this->orderWithLines());

        $this->assertSame([['name' => 'Mug', 'sku' => 'MUG-1', 'quantity' => 1, 'unit_amount' => 1999]], $this->lastBody()['items']);
    }

    public function testItemsAreNotSentWhenOff(): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);

        $this->processor(['MODULE_PAYMENT_ROUTABLE_SEND_ITEMS' => 'False'])->process($this->orderWithLines());

        $this->assertArrayNotHasKey('items', $this->lastBody());
    }

    public function testItemsThatNoLongerAddUpAreNotSent(): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);

        $this->processor()->process($this->setTotal($this->orderWithLines(), '24.99'));

        $this->assertArrayNotHasKey('items', $this->lastBody());
    }

    public function testTheSameTotalReplaysTheSameKey(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment());
        $this->api->json('POST /payments', self::hosted(), 201);
        $order = $this->openHosted();

        $this->assertSame(self::CHECKOUT_URL, $this->processor()->process($order));

        $this->assertSame('zc-' . self::INSTALL . '-1-r1', $this->lastKey());
        $saved = $this->fresh($order);
        $this->assertSame('', $saved->meta(OrderMeta::CANCELED_PAYMENTS));
        $this->assertSame('1', $saved->meta(OrderMeta::ATTEMPT));
        $this->assertSame([], $this->notes($saved), 'the same payment is not noted twice');
    }

    public function testAChangedTotalCancelsTheOldPaymentAndStartsANewAttempt(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment());
        $this->api->json('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']), 202);
        $this->api->json('POST /payments', self::hosted(['id' => 'pay_2']), 201);
        $order = $this->openHosted('999:EUR');

        $this->processor()->process($order);

        $this->assertStringEndsWith('/v1/payments/pay_1/cancel', $this->api->requests[1]->url);
        $this->assertSame('zc-' . self::INSTALL . '-1-r2', $this->lastKey());
        $saved = $this->fresh($order);
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame('pay_1', $saved->meta(OrderMeta::CANCELED_PAYMENTS));
        $this->assertSame('2', $saved->meta(OrderMeta::ATTEMPT));
        $this->assertSame('1999:EUR', $saved->meta(OrderMeta::PAYMENT_FINGERPRINT));
    }

    public function testACancelConflictIsFine(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment());
        $this->api->error('POST /payments/pay_1/cancel', 409, 'invalid_request_error', 'payment_unexpected_state');
        $this->api->json('POST /payments', self::hosted(['id' => 'pay_2']), 201);
        $order = $this->openHosted('999:EUR');

        $this->assertSame(self::CHECKOUT_URL, $this->processor()->process($order));
        $this->assertSame('pay_1', $this->fresh($order)->meta(OrderMeta::CANCELED_PAYMENTS));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function finished(): iterable
    {
        yield 'failed' => ['failed'];
        yield 'expired' => ['expired'];
        yield 'canceled' => ['canceled'];
    }

    #[DataProvider('finished')]
    public function testAFinishedPaymentStartsANewAttemptWithoutACancel(string $status): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => $status]));
        $this->api->json('POST /payments', self::hosted(['id' => 'pay_2']), 201);
        $order = $this->openHosted('1999:EUR', $status);

        $this->processor()->process($order);

        $this->assertCount(1, $this->creates());
        $this->assertSame([], $this->api->to('POST /payments/pay_1/cancel'));
        $this->assertSame('zc-' . self::INSTALL . '-1-r2', $this->lastKey());
        $saved = $this->fresh($order);
        $this->assertSame('', $saved->meta(OrderMeta::CANCELED_PAYMENTS));
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAYMENT_ID));
    }

    public function testAReusedKeyMovesToTheNextAttemptOnce(): void
    {
        $this->api->error('POST /payments', 409, 'invalid_request_error', 'idempotency_key_reused');
        $this->api->json('POST /payments', self::hosted(['id' => 'pay_2']), 201);
        $order = $this->order();

        $this->assertSame(self::CHECKOUT_URL, $this->processor()->process($order));

        $this->assertSame(['zc-' . self::INSTALL . '-1-r1', 'zc-' . self::INSTALL . '-1-r2'], $this->keysSent());
        $this->assertSame('2', $this->fresh($order)->meta(OrderMeta::ATTEMPT));
    }

    public function testAKeyReusedTwiceIsAShortMessage(): void
    {
        $this->api->error('POST /payments', 409, 'invalid_request_error', 'idempotency_key_reused');

        $this->expectExceptionMessage('Your payment could not be started. Please try again.');

        try {
            $this->processor()->process($this->order());
        } finally {
            $this->assertCount(2, $this->creates());
        }
    }

    public function testAReplayThatMadeANewPaymentCancelsTheOldOne(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment());
        $this->api->json('POST /payments', self::hosted(['id' => 'pay_2']), 201);
        $this->api->json('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']), 202);
        $order = $this->openHosted();

        $this->processor()->process($order);

        $this->assertStringEndsWith('/v1/payments/pay_1/cancel', $this->api->last()->url);
        $saved = $this->fresh($order);
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame('pay_1', $saved->meta(OrderMeta::CANCELED_PAYMENTS));
    }

    public function testAReplayOfAPaidPaymentGoesToTheThankYouPage(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment());
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->openHosted();

        $this->assertSame(self::SUCCESS_URL, $this->processor()->process($order));
        $this->assertTrue($this->isPaid($order));
    }

    public function testAPaymentPagePaymentWithoutALinkIsAnError(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(), 201);

        $this->expectExceptionMessage('Your payment could not be started. Please try again.');

        $this->processor()->process($this->order());
    }

    public function testAPaymentPageLinkThatIsNotHttpsIsAnError(): void
    {
        $this->api->json('POST /payments', self::hosted(['checkout' => ['url' => 'http://pay.example.com/p/pay_1']]), 201);

        $this->expectException(PaymentException::class);

        $this->processor()->process($this->order());
    }

    public function testAnApiErrorIsAShortMessageAndALogLine(): void
    {
        $this->api->error('POST /payments', 422, 'invalid_request_error', 'invalid_amount');
        $order = $this->order();

        try {
            $this->processor()->process($order);
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('Your payment could not be started. Please try again.', $e->getMessage());
        }

        $this->assertNotSame([], $this->log->with('Payment not created.'));
        $this->assertStringContainsString('invalid_amount', $this->logText());
        $this->assertStringContainsString('req_123', $this->logText());
        $this->assertStringContainsString('order_id=1', $this->logText());
        $this->assertLogLeavesOut(['sk_test_']);
        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame(0, $this->locksHeld());
    }

    public function testAnUnavailableMethodAsksForAnother(): void
    {
        $this->api->error('POST /payments', 422, 'invalid_request_error', 'payment_method_unavailable');

        $this->expectExceptionMessage("This payment method isn't available right now. Please choose another.");

        $this->processor()->process($this->order(), '', 'ideal');
    }

    public function testNotConnectedIsAShortMessage(): void
    {
        $this->expectExceptionMessage('Your payment could not be started. Please try again.');

        $this->processor(['ROUTABLE_SECRET_KEY' => ''])->process($this->order());
    }

    public function testAMissingInstallIdIsMadeAndSavedFirst(): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);

        $this->processor(['ROUTABLE_INSTALL_ID' => ''])->process($this->order());

        $this->assertMatchesRegularExpression('/^zc-[0-9a-f]{12}-1-r1$/D', $this->lastKey());
        $this->assertSame(explode('-', $this->lastKey())[1], $this->store->values['ROUTABLE_INSTALL_ID']);
    }

    public function testAZeroTotalIsRefusedWithoutACall(): void
    {
        $this->expectExceptionMessage('This order has nothing to pay.');

        try {
            $this->processor()->process($this->order(['order_total' => '0.00']));
        } finally {
            $this->assertSame([], $this->api->requests);
        }
    }

    // Guard.

    public function testAHeldLockRefusesWithoutACall(): void
    {
        $this->holdLock();

        try {
            $this->processor()->process($this->order());
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('This order is being paid already.', $e->getMessage());
        }

        $this->assertSame([], $this->api->requests);
        $this->assertSame(1, $this->locksHeld(), "another request's lock is left alone");
    }

    public function testAPaidOrderIsRefusedWithoutACall(): void
    {
        $order = $this->orderWithPayment('pay_1', 'succeeded', [OrderMeta::PAID_BY => 'pay_1']);

        $this->expectExceptionMessage('This order is paid already.');

        try {
            $this->processor()->process($order);
        } finally {
            $this->assertSame([], $this->api->requests);
        }
    }

    public function testAnOrderWhosePaymentSucceededMeanwhileIsRefusedAndPaid(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->orderWithPayment();

        try {
            $this->processor()->process($order);
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('This order is paid already.', $e->getMessage());
        }

        $this->assertTrue($this->isPaid($order));
        $this->assertSame([], $this->creates());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function inProgress(): iterable
    {
        yield 'processing' => ['processing'];
        yield 'requires action' => ['requires_action'];
        yield 'requires capture' => ['requires_capture'];
        yield 'partly paid in crypto' => ['partially_paid'];
    }

    #[DataProvider('inProgress')]
    public function testAPaymentInProgressIsRefused(string $status): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => $status]));

        try {
            $this->processor()->process($this->orderWithPayment());
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('A payment for this order is still in progress. Please wait a moment and try again.', $e->getMessage());
        }

        $this->assertSame([], $this->creates());
        $this->assertSame(0, $this->locksHeld());
    }

    // Back from a payment left open: the shopper goes on with it, rather than being stopped.

    private const ACS_URL = 'https://acs.example/3ds?x=1';
    private const SECOND_URL = 'https://pay.example.com/p/pay_2#cs_other';

    /**
     * An order whose payment page payment was started through the processor, the shopper then going to its page.
     */
    private function started(string $method = ''): Order
    {
        $this->api->now('POST /payments', self::hosted(), 201);
        $order = $this->order();
        $this->processor()->process($order, '', $method);
        $this->assertCount(1, $this->creates());

        return $this->fresh($order);
    }

    /**
     * A payment waiting on its shopper, on a method's page.
     *
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function waiting(array $override = []): array
    {
        return FakeApi::payment($override + [
            'status' => 'requires_action',
            'next_action' => ['type' => 'payment_method', 'expires_at' => '2026-12-09T10:00:00Z'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function hostedSecond(): array
    {
        return self::hosted(['id' => 'pay_2', 'checkout' => ['url' => self::SECOND_URL, 'return_url' => self::RETURN_URL, 'expires_at' => '2026-12-08T11:05:00Z']]);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function leftOpen(): iterable
    {
        $methods = ['', 'card', 'paypal', 'klarna', 'ideal', 'bancontact', 'p24', 'trustly', 'afterpay', 'affirm', 'amazon_pay', 'cashapp', 'kakao_pay'];
        foreach ($methods as $method) {
            $action = ['type' => 'card' === $method ? 'three_d_secure' : 'payment_method', 'expires_at' => '2026-12-09T10:00:00Z'];
            $name = '' === $method ? 'any' : $method;
            yield $name . ', on its page' => [$method, 'requires_action', ['next_action' => $action]];
            yield $name . ', being decided' => [$method, 'processing', []];
        }
        yield 'multibanco, its voucher unpaid' => ['multibanco', 'requires_action', ['next_action' => ['type' => 'voucher', 'expires_at' => '2026-12-15T10:00:00Z']]];
        yield 'crypto, nothing sent' => ['crypto', 'requires_action', ['next_action' => ['type' => 'crypto', 'expires_at' => '2026-12-08T10:20:00Z']]];
        yield 'crypto, confirming' => ['crypto', 'processing', []];
        yield 'crypto, part paid' => ['crypto', 'partially_paid', []];
        yield 'approved, not captured yet' => ['card', 'requires_capture', []];
    }

    /**
     * @param array<string, mixed> $payment The rest of it.
     */
    #[DataProvider('leftOpen')]
    public function testAShopperBackFromAnOpenPaymentGoesToItsPageAgain(string $method, string $status, array $payment): void
    {
        $order = $this->started($method);
        $this->api->now('GET /payments/pay_1', FakeApi::payment(['status' => $status] + $payment));

        $this->assertSame(self::CHECKOUT_URL, $this->processor()->process($order, '', $method));

        $this->assertCount(1, $this->creates(), 'no second payment');
        $this->assertSame([], $this->api->to('POST /payments/pay_1/cancel'), 'and the first is left alone');
        $saved = $this->fresh($order);
        $this->assertSame('pay_1', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame($status, $saved->meta(OrderMeta::PAYMENT_STATUS));
        $this->assertSame('1', $saved->meta(OrderMeta::ATTEMPT));
        $this->assertFalse(StatusSync::isPaid($saved));
        $this->assertSame(0, $this->locksHeld());
        $this->assertLogLeavesOut(['cs_secret']);
    }

    public function testBackAgainAndAgainIsAlwaysTheSamePage(): void
    {
        $order = $this->started('paypal');
        $this->api->now('GET /payments/pay_1', self::waiting());
        for ($i = 0; $i < 5; ++$i) {
            $this->assertSame(self::CHECKOUT_URL, $this->processor()->process($this->fresh($order), '', 'paypal'));
        }

        $this->assertCount(1, $this->creates());
    }

    // Another way to pay picked at the shop while a method's page is left open (requires_action): a new payment, the
    // old one cancelled where the API still lets it, else left listed as earlier, so if it's paid too it's noted.

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function switches(): iterable
    {
        yield 'PayPal, then Klarna' => ['paypal', 'klarna'];
        yield 'PayPal, then card on the page' => ['paypal', 'card'];
        yield 'PayPal, then the page\'s choice' => ['paypal', ''];
        yield 'the page\'s choice, then PayPal' => ['', 'paypal'];
        yield 'card on the page, then iDEAL' => ['card', 'ideal'];
        yield 'Klarna, then crypto' => ['klarna', 'crypto'];
        yield 'Multibanco voucher, then card' => ['multibanco', 'card'];
    }

    #[DataProvider('switches')]
    public function testAnotherMethodPickedWhileOneIsOnItsPageStartsANewPayment(string $first, string $next): void
    {
        $order = $this->started($first);
        $this->api->now('GET /payments/pay_1', self::waiting());
        $this->api->now('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']), 202);
        $this->api->now('POST /payments', self::hostedSecond(), 201);

        $this->assertSame(self::SECOND_URL, $this->processor()->process($order, '', $next));

        $this->assertCount(2, $this->creates());
        $this->assertCount(1, $this->api->to('POST /payments/pay_1/cancel'), 'the old one is cancelled first');
        $this->assertLessThan($this->requestIndex('POST /payments'), $this->requestIndex('POST /payments/pay_1/cancel'));
        $this->assertSame('zc-' . self::INSTALL . '-1-r2', $this->lastKey(), 'a new key');
        if ('' === $next) {
            $this->assertArrayNotHasKey('payment_method', $this->lastBody());
        } else {
            $this->assertSame($next, $this->lastBody()['payment_method']);
        }
        $saved = $this->fresh($order);
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame($next, $saved->meta(OrderMeta::METHOD));
        $this->assertSame('2', $saved->meta(OrderMeta::ATTEMPT));
        $this->assertContains('pay_1', StatusSync::canceled($saved), 'the old one is listed as earlier');
        $this->assertStringContainsString('The shopper chose another way to pay: Routable payment pay_1 was cancelled.', $this->noteText($order));
        $this->assertFalse(StatusSync::isPaid($saved));
        $this->assertSame(0, $this->locksHeld());
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function cancelRefusals(): iterable
    {
        yield 'already at its gateway' => [409, 'invalid_request_error', 'payment_unexpected_state'];
        yield 'gone' => [404, 'invalid_request_error', 'resource_missing'];
        yield 'API down' => [500, 'api_error', 'internal_error'];
    }

    #[DataProvider('cancelRefusals')]
    public function testAnotherMethodStartsANewPaymentEvenWhenTheOldOneCantBeCancelled(int $status, string $type, string $code): void
    {
        $order = $this->started('paypal');
        $this->api->now('GET /payments/pay_1', self::waiting());
        $this->api->error('POST /payments/pay_1/cancel', $status, $type, $code);
        $this->api->now('POST /payments', self::hostedSecond(), 201);

        $this->assertSame(self::SECOND_URL, $this->processor()->process($order, '', 'klarna'));

        $this->assertCount(2, $this->creates());
        $saved = $this->fresh($order);
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertContains('pay_1', StatusSync::canceled($saved));
        $this->assertStringContainsString(
            'The shopper chose another way to pay: Routable payment pay_1 could not be cancelled. If it is paid too, it will be noted on this order.',
            $this->noteText($order)
        );
    }

    public function testTheSameMethodPickedAgainGoesBackToItsPage(): void
    {
        $order = $this->started('paypal');
        $this->api->now('GET /payments/pay_1', self::waiting());

        $this->assertSame(self::CHECKOUT_URL, $this->processor()->process($order, '', 'paypal'));
        $this->assertCount(1, $this->creates());
        $this->assertSame([], $this->api->to('POST /payments/pay_1/cancel'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function moneyMoving(): iterable
    {
        yield 'being decided' => ['processing'];
        yield 'approved, not captured yet' => ['requires_capture'];
        yield 'part paid in crypto' => ['partially_paid'];
    }

    #[DataProvider('moneyMoving')]
    public function testAnotherMethodNeverPaysNextToMoneyAlreadyMoving(string $status): void
    {
        $order = $this->started('crypto');
        $this->api->now('GET /payments/pay_1', FakeApi::payment(['status' => $status]));
        foreach (['paypal', 'card', ''] as $next) {
            $this->assertSame(self::CHECKOUT_URL, $this->processor()->process($this->fresh($order), '', $next), $next);
        }

        $this->assertCount(1, $this->creates());
        $this->assertSame([], $this->api->to('POST /payments/pay_1/cancel'));
        $this->assertSame('crypto', $this->fresh($order)->meta(OrderMeta::METHOD));
    }

    public function testAnotherMethodWithAChangedTotalIsANewPaymentForTheNewTotal(): void
    {
        $order = $this->setTotal($this->started('paypal'), '29.99');
        $this->api->now('GET /payments/pay_1', self::waiting());
        $this->api->now('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']), 202);
        $this->api->now('POST /payments', self::hostedSecond(), 201);

        $this->assertSame(self::SECOND_URL, $this->processor()->process($order, '', 'klarna'));
        $this->assertSame(2999, $this->lastBody()['amount']);
    }

    public function testBackFromTheSecondMethodGoesToTheSecondsPage(): void
    {
        $order = $this->switched();

        $this->api->now('GET /payments/pay_2', self::waiting(['id' => 'pay_2']));
        $this->assertSame(self::SECOND_URL, $this->processor()->process($this->fresh($order), '', 'klarna'));
        $this->assertCount(2, $this->creates());
    }

    /**
     * An order whose PayPal payment was left on its page for Klarna, both still open.
     */
    private function switched(): Order
    {
        $order = $this->started('paypal');
        $this->api->now('GET /payments/pay_1', self::waiting());
        $this->api->error('POST /payments/pay_1/cancel', 409, 'invalid_request_error', 'payment_unexpected_state');
        $this->api->now('POST /payments', self::hostedSecond(), 201);
        $this->processor()->process($order, '', 'klarna');

        return $this->fresh($order);
    }

    private function statusSync(): StatusSync
    {
        return new StatusSync($this->clients(), $this->locks(), $this->logger(), $this->orders, $this->settings(), FakeUrls::SITE);
    }

    public function testTheOldMethodPaidFirstPaysTheOrderAndTheNewOneIsClosed(): void
    {
        $order = $this->switched();
        $this->api->now('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $this->api->now('POST /payments/pay_2/cancel', FakeApi::payment(['id' => 'pay_2', 'status' => 'canceled']), 202);

        $this->statusSync()->sync($order, 'pay_1');

        $this->assertTrue($this->isPaid($order));
        $this->assertSame('pay_1', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));
        $this->assertCount(1, $this->api->to('POST /payments/pay_2/cancel'));
        $this->assertSame([], $this->api->to('POST /refunds'), 'no refund');
    }

    public function testBothMethodsPaidNotesTheSecondAndRefundsNothing(): void
    {
        $order = $this->switched();
        $this->api->now('GET /payments/pay_2', FakeApi::payment(['id' => 'pay_2', 'status' => 'succeeded']));
        $this->statusSync()->sync($order, 'pay_2');
        $this->assertTrue($this->isPaid($order));

        $this->api->now('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $this->statusSync()->sync($this->fresh($order), 'pay_1');

        $this->assertSame('pay_2', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID), 'the order stays paid by the new one');
        $this->assertStringContainsString('Routable payment pay_1 also succeeded, but this order is paid by pay_2.', $this->noteText($order));
        $this->assertSame([], $this->api->to('POST /refunds'), 'no refund');
    }

    public function testTheOldMethodFailingLaterChangesNothing(): void
    {
        $order = $this->switched();
        $this->api->now('GET /payments/pay_1', FakeApi::payment(['status' => 'failed']));

        $this->statusSync()->sync($order, 'pay_1');

        $saved = $this->fresh($order);
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertFalse(StatusSync::isFailed($saved));
    }

    /**
     * Where the last request to a route is among those sent, -1 for none.
     */
    private function requestIndex(string $route): int
    {
        $found = -1;
        foreach ($this->api->requests as $i => $request) {
            $path = (string) preg_replace('#^.*?/v1#', '', (string) parse_url($request->url, PHP_URL_PATH));
            if ($request->method . ' ' . $path === $route) {
                $found = $i;
            }
        }

        return $found;
    }

    public function testChangedSettingsStillGoToTheOpenPaymentsPage(): void
    {
        $order = $this->started('paypal');
        $this->api->now('GET /payments/pay_1', self::waiting());

        $changed = ['MODULE_PAYMENT_ROUTABLE_CHECKOUT_LANGUAGE' => 'fr', 'ROUTABLE_CHECKOUT_BRAND' => 'cb_new'];
        $this->assertSame(self::CHECKOUT_URL, $this->processor($changed)->process($order, '', 'paypal'));
        $this->assertCount(1, $this->creates());
    }

    public function testCardFieldsAfterAMethodLeftOnItsPageCancelItAndChargeTheCard(): void
    {
        $order = $this->started('paypal');
        $this->api->now('GET /payments/pay_1', self::waiting());
        $this->api->now('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']), 202);
        $this->api->now('POST /payments', FakeApi::payment(self::SECOND_PAID));

        $this->assertSame(self::SUCCESS_URL, $this->processor(self::inline())->process($order, self::TOKEN, 'card'));
        $this->assertCount(2, $this->creates());
        $this->assertSame(self::TOKEN, $this->lastBody()['card_token']);
        $this->assertCount(1, $this->api->to('POST /payments/pay_1/cancel'));
        $saved = $this->fresh($order);
        $this->assertSame('inline', $saved->meta(OrderMeta::INTEGRATION));
        $this->assertContains('pay_1', StatusSync::canceled($saved));
        $this->assertTrue($this->isPaid($order));
    }

    public function testAMethodThatWasPaidWhileAwayIsNotPaidAgain(): void
    {
        $order = $this->started('paypal');
        $this->api->now('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));

        try {
            $this->processor()->process($order, '', 'paypal');
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('This order is paid already.', $e->getMessage());
        }

        $this->assertTrue($this->isPaid($order));
        $this->assertCount(1, $this->creates());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function closedWhileAway(): iterable
    {
        foreach (['failed', 'expired', 'canceled'] as $status) {
            foreach (['paypal', 'klarna', 'card', ''] as $next) {
                yield $status . ', then ' . ('' === $next ? 'any' : $next) => [$status, $next];
            }
        }
    }

    #[DataProvider('closedWhileAway')]
    public function testAMethodThatEndedWhileAwayStartsANewPayment(string $status, string $next): void
    {
        $order = $this->started('paypal');
        $this->api->now('GET /payments/pay_1', FakeApi::payment(['status' => $status]));
        $this->api->now('POST /payments', self::hostedSecond(), 201);

        $this->assertSame(self::SECOND_URL, $this->processor()->process($order, '', $next));
        $this->assertCount(2, $this->creates());
        $this->assertSame('zc-' . self::INSTALL . '-1-r2', $this->lastKey());
        $this->assertSame('pay_2', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));

        // Back from the second: its page, not the first's.
        $this->api->now('GET /payments/pay_2', self::waiting(['id' => 'pay_2']));
        $this->assertSame(self::SECOND_URL, $this->processor()->process($this->fresh($order), '', $next));
        $this->assertCount(2, $this->creates());
    }

    public function testAMethodTheShopperCancelledAtItsGatewayLetsAnotherBePicked(): void
    {
        $order = $this->started('paypal');
        $this->api->now('GET /payments/pay_1', FakeApi::payment([])); // Open again: nothing picked.
        $this->api->now('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']), 202);
        $this->api->now('POST /payments', self::hostedSecond(), 201);

        $this->assertSame(self::SECOND_URL, $this->processor()->process($order, '', 'klarna'));
        $this->assertCount(1, $this->api->to('POST /payments/pay_1/cancel'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stillOpen(): iterable
    {
        yield 'on its page' => ['requires_action'];
        yield 'being decided' => ['processing'];
        yield 'part paid' => ['partially_paid'];
    }

    #[DataProvider('stillOpen')]
    public function testAnOpenPaymentForAnotherTotalIsNeitherResumedNorPaidNextTo(string $status): void
    {
        $order = $this->setTotal($this->started('paypal'), '29.99');
        $this->api->now('GET /payments/pay_1', FakeApi::payment(['status' => $status]));

        try {
            $this->processor()->process($order, '', 'paypal');
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('A payment for this order is still in progress. Please wait a moment and try again.', $e->getMessage());
        }
        $this->assertCount(1, $this->creates());
    }

    public function testNoAnswerFromTheApiNeverStartsASecondPayment(): void
    {
        $order = $this->started('paypal');
        $order->setMeta(OrderMeta::PAYMENT_STATUS, 'requires_action');
        $order->save();
        $this->api->unreachable('GET /payments/pay_1');

        try {
            $this->processor()->process($this->fresh($order), '', 'paypal');
            $this->fail('No exception.');
        } catch (PaymentException) {
            $this->assertCount(1, $this->creates());
        }
    }

    public function testThePagesLinkIsKeptOnlyForItsOwnPayment(): void
    {
        $order = $this->started('paypal');
        $order->setMeta(OrderMeta::PAYMENT_ID, 'pay_9'); // Another payment became the order's.
        $order->save();
        $this->api->now('GET /payments/pay_9', self::waiting(['id' => 'pay_9']));

        $this->expectException(PaymentException::class);

        $this->processor()->process($this->fresh($order), '', 'paypal');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badLinks(): iterable
    {
        yield 'not https' => ['pay_1 http://pay.example.com/p/pay_1'];
        yield 'a script' => ['pay_1 javascript:alert(1)'];
        yield 'no payment' => [self::CHECKOUT_URL];
        yield 'empty' => ['pay_1 '];
    }

    #[DataProvider('badLinks')]
    public function testOnlyAnHttpsLinkIsGoneTo(string $saved): void
    {
        $order = $this->started('paypal');
        $order->setMeta(OrderMeta::CHECKOUT_URL, $saved);
        $order->save();
        $this->api->now('GET /payments/pay_1', self::waiting());

        $this->expectException(PaymentException::class);

        $this->processor()->process($this->fresh($order), '', 'paypal');
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function ages(): iterable
    {
        $short = 'https://checkout.example.com/c/Vq3mY2xN8bR5tK1wE7uH0a';
        yield 'a link with its secret, in time' => [self::CHECKOUT_URL, '+10 minutes', true];
        yield 'a link with its secret, past the page' => [self::CHECKOUT_URL, '-1 minute', false];
        yield 'a short link, in time' => [$short, '+10 minutes', true];
        yield 'a short link, past the page' => [$short, '-1 minute', true];
    }

    #[DataProvider('ages')]
    public function testALinkWhoseSecretHasRunOutIsNotGoneTo(string $url, string $expires, bool $goes): void
    {
        $order = $this->started('paypal');
        $order->setMeta(OrderMeta::CHECKOUT_URL, 'pay_1 ' . $url);
        $order->save();
        $this->api->now('GET /payments/pay_1', self::waiting([
            'checkout' => ['return_url' => self::RETURN_URL, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($expires))],
        ]));

        if (!$goes) {
            $this->expectException(PaymentException::class);
        }

        $this->assertSame($url, $this->processor()->process($this->fresh($order), '', 'paypal'));
    }

    public function testAPaymentFromBeforeLinksWereKeptIsBeingDecidedOnTheConfirmingPage(): void
    {
        $order = $this->started('paypal');
        $order->deleteMeta(OrderMeta::CHECKOUT_URL);
        $order->save();
        $this->api->now('GET /payments/pay_1', FakeApi::payment(['status' => 'processing']));

        $this->assertSame(self::RETURN_URL, $this->processor()->process($this->fresh($order), '', 'paypal'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function ended(): iterable
    {
        yield 'paid' => [['status' => 'succeeded']];
        yield 'declined' => [FakeApi::declined('No.')];
        yield 'expired' => [['status' => 'expired']];
        yield 'canceled' => [['status' => 'canceled']];
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('ended')]
    public function testTheLinkIsForgottenOnceThePaymentEnds(array $payment): void
    {
        $order = $this->started('paypal');
        $this->assertSame('pay_1 ' . self::CHECKOUT_URL, $order->meta(OrderMeta::CHECKOUT_URL));
        $this->api->now('GET /payments/pay_1', FakeApi::payment($payment));

        (new StatusSync($this->clients(), $this->locks(), $this->logger(), $this->orders, $this->settings(), FakeUrls::SITE))->refreshPayment($order);

        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::CHECKOUT_URL));
    }

    /**
     * An order whose card fields payment waits on 3-D Secure.
     */
    private function atTheBank(): Order
    {
        $this->api->now('POST /payments', self::action(self::ACS_URL));
        $order = $this->order();
        $this->processor(self::inline())->process($order, self::TOKEN);

        return $this->fresh($order);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function nextTries(): iterable
    {
        yield 'another card' => [self::NEW_TOKEN, 'card'];
        yield 'another card, no methods shown' => [self::NEW_TOKEN, ''];
    }

    #[DataProvider('nextTries')]
    public function testBackFromTheBankGoesBackToIt(string $token, string $method): void
    {
        $order = $this->atTheBank();
        $this->api->now('GET /payments/pay_1', self::action(self::ACS_URL));

        $this->assertSame(self::ACS_URL, $this->processor(self::inline())->process($order, $token, $method));
        $this->assertCount(1, $this->creates(), 'no second charge');
        $this->assertLogLeavesOut(['acs.example']);
        $this->assertStringNotContainsString('acs.example', (string) $this->db->value('SELECT GROUP_CONCAT(meta_value) FROM ' . $this->db->table(Schema::ORDER_META)), 'never kept');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methodsAfterTheBank(): iterable
    {
        yield 'PayPal' => ['paypal'];
        yield 'Klarna' => ['klarna'];
    }

    #[DataProvider('methodsAfterTheBank')]
    public function testAMethodPickedAfterLeavingTheBankStartsANewPayment(string $method): void
    {
        $order = $this->atTheBank();
        $this->api->now('GET /payments/pay_1', self::action(self::ACS_URL));
        $this->api->now('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']), 202);
        $this->api->now('POST /payments', self::hostedSecond(), 201);

        $this->assertSame(self::SECOND_URL, $this->processor(self::inline())->process($order, '', $method));
        $this->assertCount(2, $this->creates());
        $this->assertSame($method, $this->lastBody()['payment_method']);
        $saved = $this->fresh($order);
        $this->assertSame('redirect', $saved->meta(OrderMeta::INTEGRATION));
        $this->assertContains('pay_1', StatusSync::canceled($saved));
    }

    public function testBackFromTheBankWhileItDecidesIsTheConfirmingPage(): void
    {
        $order = $this->atTheBank();
        $this->api->now('GET /payments/pay_1', FakeApi::payment(['status' => 'processing']));

        $this->assertSame(self::RETURN_URL, $this->processor(self::inline())->process($order, self::NEW_TOKEN));
        $this->assertCount(1, $this->creates());
    }

    public function testBackFromAFailedBankCheckTakesTheNewCard(): void
    {
        $order = $this->atTheBank();
        $this->api->now('GET /payments/pay_1', FakeApi::payment(FakeApi::declined('No.')));
        $this->api->now('POST /payments', FakeApi::payment(self::SECOND_PAID));

        $this->assertSame(self::SUCCESS_URL, $this->processor(self::inline())->process($order, self::NEW_TOKEN));
        $this->assertCount(2, $this->creates());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badBanks(): iterable
    {
        yield 'none' => [self::waiting()];
        yield 'a script' => [self::action('javascript:alert(1)')];
        yield 'not https' => [self::action('http://acs.example/3ds')];
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('badBanks')]
    public function testABankPageThatIsNotHttpsIsNeverGoneTo(array $payment): void
    {
        $order = $this->atTheBank();
        $this->api->now('GET /payments/pay_1', $payment);

        $this->expectException(PaymentException::class);

        $this->processor(self::inline())->process($order, self::NEW_TOKEN);
    }

    public function testBackFromTheBankWithAnotherTotalIsNotSentToPayTheOldOne(): void
    {
        $order = $this->setTotal($this->atTheBank(), '29.99');
        $this->api->now('GET /payments/pay_1', self::action(self::ACS_URL));

        $this->expectException(PaymentException::class);

        $this->processor(self::inline())->process($order, self::NEW_TOKEN);
    }

    public function testCardFieldsAfterAPaymentPageForgetItsLink(): void
    {
        $order = $this->started('paypal');
        $this->api->now('GET /payments/pay_1', FakeApi::payment(['status' => 'expired']));
        $this->api->now('POST /payments', self::action(self::ACS_URL, ['id' => 'pay_2']));

        $this->processor(self::inline())->process($order, self::TOKEN, 'card');

        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::CHECKOUT_URL));
    }

    public function testAnUncheckableInProgressPaymentIsRefused(): void
    {
        $this->api->error('GET /payments/pay_1', 404, 'invalid_request_error', 'resource_missing');

        $this->expectException(PaymentException::class);

        try {
            $this->processor()->process($this->orderWithPayment('pay_1', 'processing'));
        } finally {
            $this->assertSame([], $this->creates());
        }
    }

    public function testAnOrderPlacedWithAnotherModuleIsRefusedWithoutACall(): void
    {
        $this->expectException(PaymentException::class);

        try {
            $this->processor()->process($this->order(['payment_module_code' => 'cod']));
        } finally {
            $this->assertSame([], $this->api->requests);
        }
    }

    // Card fields.

    public function testCardFieldsPayWithTheTokenAndGoToTheThankYouPage(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->guestOrder();

        $url = $this->processor(self::inline(['ROUTABLE_CHECKOUT_BRAND' => 'cb_1', 'ROUTABLE_ROUTING_PROFILE' => 'rp_1']))->process($order, self::TOKEN);

        $this->assertSame(self::SUCCESS_URL, $url);
        $this->assertSame(
            [
                'amount' => 1999,
                'currency' => 'EUR',
                'card_token' => self::TOKEN,
                'return_url' => self::RETURN_URL,
                'sync' => true,
                'description' => 'Order 1',
                'metadata' => ['zc_order_id' => '1', 'zc_site' => FakeUrls::SITE],
                'routing_profile' => 'rp_1',
                'billing_address' => self::ADDRESS,
                'customer' => self::notKept(),
            ],
            $this->lastBody()
        );
        $this->assertSame(self::KEY, $this->lastKey());
        $this->assertTrue($this->isPaid($order));
        $saved = $this->fresh($order);
        $this->assertSame('pay_1', $saved->meta(OrderMeta::PAID_BY));
        $this->assertSame('inline', $saved->meta(OrderMeta::INTEGRATION));
        $this->assertSame(self::KEY, $saved->meta(OrderMeta::IDEMPOTENCY_KEY));
        $this->assertSame('', $saved->meta(OrderMeta::PENDING_REQUEST));
        $this->assertSame(0, $this->locksHeld());
        $this->assertLogLeavesOut([self::TOKEN]);
    }

    public function testCardFieldsThreeDSecureSendsTheShopperToTheActionUrl(): void
    {
        $this->api->json('POST /payments', self::action('https://acs.example/3ds?x=1'));
        $order = $this->order();

        $this->assertSame('https://acs.example/3ds?x=1', $this->processor(self::inline())->process($order, self::TOKEN));

        $saved = $this->fresh($order);
        $this->assertSame(self::PENDING, $saved->statusId());
        $this->assertSame('requires_action', $saved->meta(OrderMeta::PAYMENT_STATUS));
        $this->assertLogLeavesOut(['acs.example']);
    }

    public function testCardFieldsThreeDSecureWithoutAnHttpsUrlGoesToTheConfirmingPage(): void
    {
        $this->api->json('POST /payments', self::action('javascript:alert(1)'));

        $this->assertSame(self::RETURN_URL, $this->processor(self::inline())->process($this->order(), self::TOKEN));
    }

    public function testCardFieldsDeclineIsTheDeclineMessage(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(FakeApi::declined('Insufficient funds.')));
        $order = $this->order();

        try {
            $this->processor(self::inline())->process($order, self::TOKEN);
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('Insufficient funds.', $e->getMessage());
        }

        $saved = $this->fresh($order);
        $this->assertSame(self::FAILED, $saved->statusId());
        $this->assertSame('pay_1', $saved->meta(OrderMeta::PAYMENT_ID));
    }

    public function testCardFieldsStillProcessingGoToTheConfirmingPage(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'processing']), 202);

        $this->assertSame(self::RETURN_URL, $this->processor(self::inline())->process($this->order(), self::TOKEN));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badTokens(): iterable
    {
        yield 'empty' => [''];
        yield 'saved card token' => ['tok_abcdefghijklmnopqrstuvwx'];
        yield 'short' => ['otok_abc'];
        yield 'long' => [self::TOKEN . 'x'];
        yield 'symbols' => ['otok_abcdefghijklmnopqrstu<>"'];
        yield 'newline' => [self::TOKEN . "\n"];
    }

    #[DataProvider('badTokens')]
    public function testCardFieldsRefuseABadTokenWithoutACall(string $token): void
    {
        try {
            $this->processor(self::inline())->process($this->order(), $token);
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('Please enter your card details again.', $e->getMessage());
        }

        $this->assertSame([], $this->api->requests);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function spentTokens(): iterable
    {
        yield 'used' => ['card_token_used'];
        yield 'expired' => ['card_token_expired'];
        yield 'not found' => ['card_not_found'];
    }

    #[DataProvider('spentTokens')]
    public function testCardFieldsSpentTokenAsksForTheCardAgain(string $code): void
    {
        $this->api->error('POST /payments', 422, 'invalid_request_error', $code);
        $order = $this->order();

        try {
            $this->processor(self::inline())->process($order, self::TOKEN);
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('Please enter your card details again.', $e->getMessage());
        }

        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::PENDING_REQUEST), 'nothing is left to replay');
    }

    public function testCardFieldsCancelAnOpenPaymentPagePaymentFirst(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment());
        $this->api->json('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']), 202);
        $this->api->json('POST /payments', FakeApi::payment(self::SECOND_PAID));
        $order = $this->openHosted();

        $this->processor(self::inline())->process($order, self::TOKEN);

        $this->assertStringEndsWith('/v1/payments/pay_1/cancel', $this->api->requests[1]->url);
        $saved = $this->fresh($order);
        $this->assertSame('pay_1', $saved->meta(OrderMeta::CANCELED_PAYMENTS));
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertTrue($this->isPaid($order));
    }

    public function testCardFieldsDeclinedThenAnotherCardStaysOnOnePayment(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'declined'] + FakeApi::declined('Your card was declined.')));
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->order();

        try {
            $this->processor(self::inline())->process($order, self::TOKEN);
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('Your card was declined.', $e->getMessage());
        }
        $this->assertSame('declined', $this->fresh($order)->meta(OrderMeta::PAYMENT_STATUS));

        $this->processor(self::inline())->process($this->fresh($order), self::NEW_TOKEN);

        foreach ($this->api->requests as $request) {
            $this->assertStringEndsNotWith('/cancel', $request->url, 'the API puts the next card on the same payment');
        }
        $this->assertSame('pay_1', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));
        $this->assertTrue($this->isPaid($order));
    }

    public function testAPaymentPageDeclineIsClosedBeforeTheCardFieldsPay(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(self::SECOND_PAID));
        $this->api->json('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']));
        $order = $this->openHosted('1999:EUR', 'declined');

        $this->processor(self::inline())->process($order, self::TOKEN);

        $this->assertStringEndsWith('/v1/payments/pay_1/cancel', $this->api->requests[1]->url);
        $this->assertSame('pay_2', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));
    }

    public function testCardFieldsAfterAFailureMakeANewPayment(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(self::SECOND_PAID));
        $order = $this->orderWithPayment('pay_1', 'failed', [OrderMeta::INTEGRATION => 'inline', OrderMeta::FAILED => 'yes']);

        $this->processor(self::inline())->process($order, self::TOKEN);

        $this->assertCount(1, $this->api->requests);
        $this->assertSame('pay_2', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));
        $this->assertTrue($this->isPaid($order));
    }

    public function testCardFieldsModeNotSupportedIsAShortMessageAndAnErrorLine(): void
    {
        $this->api->error('POST /payments', 403, 'permission_error', 'mode_not_supported');

        try {
            $this->processor(self::inline())->process($this->order(), self::TOKEN);
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('Your payment could not be processed. Please try again.', $e->getMessage());
        }

        $this->assertStringContainsString('mode_not_supported', $this->logText());
    }

    public function testALiteAccountAlwaysUsesThePaymentPage(): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);

        $url = $this->processor(self::inline(['ROUTABLE_ACCOUNT_MODE' => 'lite']))->process($this->order(), self::TOKEN);

        $this->assertSame(self::CHECKOUT_URL, $url);
        $this->assertArrayNotHasKey('card_token', $this->lastBody());
    }

    public function testCardFieldsNeverSendACancelLinkOrLanguage(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'succeeded']));

        $this->processor(self::inline())->process($this->order(), self::TOKEN);

        $this->assertArrayNotHasKey('cancel_url', $this->lastBody());
        $this->assertArrayNotHasKey('locale', $this->lastBody());
    }

    // Customers, on both integrations.

    /**
     * @return array<string, array{string}>
     */
    public static function integrations(): array
    {
        return ['payment page' => ['redirect'], 'card fields' => ['inline']];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function answer(string $integration, array $fields = []): void
    {
        if ('inline' === $integration) {
            $this->api->json('POST /payments', FakeApi::payment($fields + ['status' => 'succeeded']));

            return;
        }
        $this->api->json('POST /payments', self::hosted($fields), 201);
    }

    /**
     * @param array<string, string> $settings
     */
    private function pay(string $integration, Order $order, array $settings = []): string
    {
        return $this->processor($settings + ['MODULE_PAYMENT_ROUTABLE_INTEGRATION' => $integration])->process($order, 'inline' === $integration ? self::TOKEN : '');
    }

    #[DataProvider('integrations')]
    public function testAGuestSendsTheirDetailsWithNoCustomerKept(string $integration): void
    {
        $this->answer($integration);

        $this->pay($integration, $this->guestOrder());

        $this->assertSame([self::notKept()], $this->customersSent());
        $this->assertNull($this->savedCustomer());
    }

    #[DataProvider('integrations')]
    public function testTheFirstPaymentSendsTheDetailsAndSavesTheId(string $integration): void
    {
        $this->answer($integration, ['customer' => self::CUSTOMER]);

        $this->pay($integration, $this->order());

        $this->assertSame([self::details()], $this->customersSent());
        $this->assertSame(self::CUSTOMER, $this->savedCustomer());
    }

    #[DataProvider('integrations')]
    public function testASavedIdGoesAlone(string $integration): void
    {
        $this->saveCustomer(self::CUSTOMER);
        $this->answer($integration, ['customer' => self::CUSTOMER]);

        $this->pay($integration, $this->order());

        $this->assertSame([['id' => self::CUSTOMER]], $this->customersSent());
    }

    #[DataProvider('integrations')]
    public function testADeletedCustomerIsMadeAgainUnderANewKey(string $integration): void
    {
        $this->saveCustomer(self::CUSTOMER);
        $this->api->error('POST /payments', 404, 'invalid_request_error', 'customer_not_found', 'customer.id');
        $this->answer($integration, ['customer' => self::NEW_CUSTOMER]);
        $order = $this->order();

        $this->pay($integration, $order);

        $this->assertSame([['id' => self::CUSTOMER], self::details()], $this->customersSent());
        $keys = $this->keysSent();
        $this->assertNotSame($keys[0], $keys[1], 'a refusal is replayed under its key');
        $this->assertSame(self::NEW_CUSTOMER, $this->savedCustomer());
        $this->assertSame('pay_1', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));
    }

    #[DataProvider('integrations')]
    public function testRefusedGuestDetailsPayWithNone(string $integration): void
    {
        $this->api->error('POST /payments', 422, 'invalid_request_error', 'invalid_email', 'customer.email');
        $this->answer($integration);
        $order = $this->guestOrder();

        $this->pay($integration, $order);

        $this->assertSame([self::notKept(), null], $this->customersSent());
        $this->assertSame('pay_1', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));
        $this->assertLogLeavesOut(['ada@example.com', 'Lovelace', '7946']);
    }

    #[DataProvider('integrations')]
    public function testRefusedDetailsPayWithNoCustomerKeptAndWithoutTheFieldRefused(string $integration): void
    {
        $this->api->error('POST /payments', 422, 'invalid_request_error', 'invalid_name', 'customer.name');
        $this->answer($integration);
        $order = $this->order();

        $this->pay($integration, $order);

        $withoutName = ['create' => false, 'email' => 'ada@example.com', 'phone' => '+44 20 7946 0000'];
        $this->assertSame([self::details(), $withoutName], $this->customersSent());
        $this->assertNull($this->savedCustomer());
        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::PENDING_REQUEST));
        $this->assertLogLeavesOut(['ada@example.com', 'Lovelace', '7946']);
    }

    public function testACardFieldsRetryKeepsTheTokenUnderItsOwnKey(): void
    {
        $this->api->error('POST /payments', 422, 'invalid_request_error', 'invalid_name', 'customer.name');
        $this->answer('inline');

        $this->pay('inline', $this->order());

        $this->assertSame([self::KEY, self::KEY . '-c1'], $this->keysSent());
        $this->assertSame(self::TOKEN, FakeApi::body($this->creates()[1])['card_token']);
    }

    #[DataProvider('integrations')]
    public function testLogsNeverCarryTheShoppersDetails(string $integration): void
    {
        $this->saveCustomer(self::CUSTOMER);
        $this->api->error('POST /payments', 422, 'invalid_request_error', 'invalid_email', 'customer.email');
        $this->answer($integration, ['customer' => self::CUSTOMER]);

        $this->pay($integration, $this->order(), [
            'MODULE_PAYMENT_ROUTABLE_DEBUG_LOG' => 'True',
            'MODULE_PAYMENT_ROUTABLE_LOG_REQUESTS' => 'True',
            'MODULE_PAYMENT_ROUTABLE_LOG_RESPONSES' => 'True',
        ]);

        $this->assertNotSame('', $this->logText());
        $this->assertLogLeavesOut(['ada@example.com', 'Lovelace', '7946', '1 Main St', 'Berlin']); // The postcode and country stay, by the SDK's rule.
    }

    #[DataProvider('integrations')]
    public function testARefusalOfAnotherFieldIsNotRetried(string $integration): void
    {
        $this->api->error('POST /payments', 404, 'invalid_request_error', 'resource_missing', 'routing_profile');

        try {
            $this->pay($integration, $this->order());
            $this->fail('No exception.');
        } catch (PaymentException) {
            $this->assertCount(1, $this->creates());
        }
    }

    public function testASecondAttemptOnAnOpenPaymentPagePaymentKeepsItsRequestAndKey(): void
    {
        $this->api->json('POST /payments', self::hosted(['customer' => self::CUSTOMER]), 201);
        $this->api->json('GET /payments/pay_1', FakeApi::payment());
        $order = $this->order();

        $this->pay('redirect', $order);
        $this->pay('redirect', $this->fresh($order));

        $sent = $this->customersSent();
        $this->assertSame($sent[0], $sent[1]);
        $keys = $this->keysSent();
        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame('pay_1', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));
    }

    public function testAChangedEmailOnAnOpenPaymentPagePaymentMakesANewOne(): void
    {
        $this->api->json('POST /payments', self::hosted(['customer' => self::CUSTOMER]), 201);
        $this->api->error('POST /payments', 409, 'invalid_request_error', 'idempotency_key_reused');
        $this->api->json('POST /payments', self::hosted(['id' => 'pay_2', 'customer' => self::CUSTOMER]), 201);
        $this->api->json('GET /payments/pay_1', FakeApi::payment());
        $this->api->json('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']), 202);
        $order = $this->order();

        $this->pay('redirect', $order);
        $this->db->execute('UPDATE orders SET customers_email_address = ? WHERE orders_id = 1', ['new@example.com']);
        $this->pay('redirect', $this->fresh($order));

        $this->assertSame(['id' => self::CUSTOMER], $this->customersSent()[2], 'made again with the ID saved since, alone');
        $saved = $this->fresh($order);
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertContains('pay_1', StatusSync::canceled($saved));
    }

    public function testADeclineStillSavesTheId(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'failed', 'customer' => self::CUSTOMER]));

        try {
            $this->processor(self::inline())->process($this->order(), self::TOKEN);
            $this->fail('No exception.');
        } catch (PaymentException) {
            $this->assertSame(self::CUSTOMER, $this->savedCustomer());
        }
    }

    public function testTheSameTokenAfterTheIdWasSavedAsksForTheCardAgain(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'failed', 'customer' => self::CUSTOMER]));
        $this->api->error('POST /payments', 409, 'invalid_request_error', 'idempotency_key_reused');
        $order = $this->order();
        try {
            $this->processor(self::inline())->process($order, self::TOKEN);
        } catch (PaymentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        try {
            $this->processor(self::inline())->process($this->fresh($order), self::TOKEN);
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('Please enter your card details again.', $e->getMessage());
        }
        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::PENDING_REQUEST), 'nothing is left to replay');
    }

    // The order lock outlasts the slowest attempt.

    public function testTheOrderLockOutlastsTheClientsWorstCase(): void
    {
        $this->api->json('POST /payments', self::hosted(), 201);
        $expiry = null;
        $this->api->onSend(function () use (&$expiry): void {
            $expiry ??= (int) $this->db->value('SELECT expires_at FROM ' . $this->db->table(Schema::LOCKS) . " WHERE lock_name = 'order_1'");
        });
        $before = time();

        $this->processor()->process($this->order());

        $this->assertGreaterThanOrEqual($before + PaymentProcessor::LOCK_TTL, $expiry);
        $this->assertGreaterThanOrEqual(ClientFactory::TIMEOUT * (ClientFactory::MAX_RETRIES + 1), PaymentProcessor::LOCK_TTL);
    }

    public function testTheOrderLockOutlastsTheMostCallsOneAttemptMakes(): void
    {
        // A lost card fields request the API now refuses, then the payment page: the replay, the refresh of the open
        // payment page payment, its cancel (the total changed), a create whose saved customer is gone, one whose new
        // customer is refused, one whose details with none kept are refused, one as a guest whose key was used, and the
        // create again.
        $this->saveCustomer(self::CUSTOMER);
        $this->api->serverError('POST /payments')->serverError('POST /payments')->serverError('POST /payments');
        $this->api->error('POST /payments', 422, 'invalid_request_error', 'card_token_expired');
        $this->api->error('POST /payments', 404, 'invalid_request_error', 'customer_not_found', 'customer.id');
        $this->api->error('POST /payments', 422, 'invalid_request_error', 'invalid_name', 'customer.name');
        $this->api->error('POST /payments', 422, 'invalid_request_error', 'invalid_email', 'customer.email');
        $this->api->error('POST /payments', 409, 'invalid_request_error', 'idempotency_key_reused');
        $this->api->json('POST /payments', self::hosted(['id' => 'pay_3']), 201);
        $this->api->json('GET /payments/pay_1', FakeApi::payment());
        $this->api->json('POST /payments/pay_1/cancel', FakeApi::payment(['status' => 'canceled']), 202);
        $order = $this->openHosted('999:EUR');
        $this->payAndFail($order);
        $sent = count($this->api->requests);

        $this->processor(['MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'redirect'])->process($this->fresh($order));

        $calls = count($this->api->requests) - $sent;
        $this->assertSame(PaymentProcessor::MAX_CALLS, $calls);
        $this->assertSame('pay_3', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));
        $this->assertGreaterThanOrEqual($calls * ClientFactory::WORST_CASE_SECONDS, PaymentProcessor::LOCK_TTL);
    }

    // Lost card fields answers: the request is saved first and replayed with the same key and token, never made again.

    public function testCardFieldsSaveTheRequestOnTheOrderBeforeTheCall(): void
    {
        $order = $this->order();
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'succeeded']));
        $savedAtCall = [];
        $this->api->onSend(function () use ($order, &$savedAtCall): void {
            $savedAtCall = $this->pending($order);
        });

        $this->processor(self::inline())->process($order, self::TOKEN);

        $this->assertSame(self::KEY, $savedAtCall['key'] ?? null, 'saved before it was sent');
        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::PENDING_REQUEST), 'an answer clears it');
    }

    public function testATimeoutKeepsTheRequestAndTheNextAttemptReplaysIt(): void
    {
        $this->api->unreachable('POST /payments')->unreachable('POST /payments')->unreachable('POST /payments');
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->order();

        $this->payAndFail($order);

        $pending = $this->pending($order);
        $this->assertSame(self::KEY, $pending['key']);
        $this->assertSame(self::TOKEN, $pending['params']['card_token']);
        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));
        $this->assertLogLeavesOut([self::TOKEN]);

        $url = $this->processor(self::inline())->process($this->fresh($order), self::NEW_TOKEN);

        $creates = $this->creates();
        $this->assertCount(4, $creates);
        $this->assertSame(self::KEY, $creates[3]->header('Idempotency-Key'));
        $this->assertSame(self::TOKEN, FakeApi::body($creates[3])['card_token']);
        foreach ($creates as $create) {
            $this->assertStringNotContainsString(self::NEW_TOKEN, (string) $create->body);
        }
        $this->assertSame(self::SUCCESS_URL, $url);
        $this->assertTrue($this->isPaid($order));
        $saved = $this->fresh($order);
        $this->assertSame('pay_1', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame(self::KEY, $saved->meta(OrderMeta::IDEMPOTENCY_KEY));
        $this->assertSame('', $saved->meta(OrderMeta::PENDING_REQUEST));
    }

    public function testA5xxAfterRetriesKeepsTheRequestAndAProcessingReplayIsNotPaidTwice(): void
    {
        $this->api->serverError('POST /payments')->serverError('POST /payments')->serverError('POST /payments');
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'processing']), 202);
        $order = $this->order();

        $this->payAndFail($order);
        $this->assertCount(3, $this->creates());
        $this->assertSame(self::KEY, $this->pending($order)['key']);

        $url = $this->processor(self::inline())->process($this->fresh($order), self::NEW_TOKEN);

        $this->assertCount(4, $this->creates());
        $this->assertSame(self::KEY, $this->lastKey());
        $this->assertSame(self::RETURN_URL, $url);
        $this->assertSame('processing', $this->fresh($order)->meta(OrderMeta::PAYMENT_STATUS));

        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'processing']));
        $this->assertSame(self::RETURN_URL, $this->processor(self::inline())->process($this->fresh($order), self::NEW_TOKEN));
        $this->assertCount(4, $this->creates());
    }

    public function testAnAbortMidCallLeavesTheRequestForTheNextAttempt(): void
    {
        // PHP's time limit ends the request with a fatal error: nothing after the call runs.
        $this->api->throws('POST /payments', new \Error('Maximum execution time of 30 seconds exceeded'));
        $this->api->json('POST /payments', self::action('https://acs.example/3ds'));
        $order = $this->order();

        try {
            $this->processor(self::inline())->process($order, self::TOKEN);
            $this->fail('No abort.');
        } catch (\Error $e) {
            $this->assertStringContainsString('Maximum execution time', $e->getMessage());
        }
        $this->assertSame(self::KEY, $this->pending($order)['key']);
        $this->db->execute('DELETE FROM ' . $this->db->table(Schema::LOCKS)); // The fatal error never released it; it expires.

        $url = $this->processor(self::inline())->process($this->fresh($order), self::NEW_TOKEN);

        $this->assertCount(2, $this->creates());
        $this->assertSame(self::KEY, $this->lastKey());
        $this->assertSame('https://acs.example/3ds', $url);
    }

    public function testAReplayStillUnansweredMakesNoNewPayment(): void
    {
        $this->api->serverError('POST /payments');
        $order = $this->order();
        $this->payAndFail($order);

        $this->payAndFail($this->fresh($order), self::NEW_TOKEN);

        foreach ($this->creates() as $create) {
            $this->assertSame(self::KEY, $create->header('Idempotency-Key'));
        }
        $this->assertSame(self::KEY, $this->pending($order)['key']);
    }

    public function testAReplayTheApiRefusesClearsItAndPaysWithTheNewToken(): void
    {
        $this->api->serverError('POST /payments')->serverError('POST /payments')->serverError('POST /payments');
        $this->api->error('POST /payments', 422, 'invalid_request_error', 'card_token_expired');
        $this->api->json('POST /payments', FakeApi::payment(self::SECOND_PAID));
        $order = $this->order();
        $this->payAndFail($order);

        $this->processor(self::inline())->process($this->fresh($order), self::NEW_TOKEN);

        $this->assertSame([self::KEY, self::KEY, self::KEY, self::KEY, 'zc-' . self::INSTALL . '-1-' . self::NEW_TOKEN], $this->keysSent());
        $saved = $this->fresh($order);
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertTrue($this->isPaid($order));
        $this->assertSame('', $saved->meta(OrderMeta::PENDING_REQUEST));
    }

    public function testAReplayThatWasDeclinedLetsTheNewTokenPay(): void
    {
        $this->api->serverError('POST /payments')->serverError('POST /payments')->serverError('POST /payments');
        $this->api->json('POST /payments', FakeApi::payment(FakeApi::declined()));
        $this->api->json('POST /payments', FakeApi::payment(self::SECOND_PAID));
        $order = $this->order();
        $this->payAndFail($order);

        $this->processor(self::inline())->process($this->fresh($order), self::NEW_TOKEN);

        $this->assertCount(5, $this->creates());
        $this->assertSame('pay_2', $this->fresh($order)->meta(OrderMeta::PAYMENT_ID));
        $this->assertTrue($this->isPaid($order));
    }

    public function testAReplayRunsEvenWhenTheStoreSwitchedToThePaymentPage(): void
    {
        $this->api->serverError('POST /payments')->serverError('POST /payments')->serverError('POST /payments');
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->order();
        $this->payAndFail($order);

        $url = $this->processor(['MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'redirect'])->process($this->fresh($order));

        $this->assertSame(self::KEY, $this->lastKey());
        $this->assertSame(self::SUCCESS_URL, $url);
        $this->assertTrue($this->isPaid($order));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadablePending(): iterable
    {
        yield 'not JSON' => ['{'];
        yield 'amount not a number' => ['{"key":"zc-x","params":{"amount":"12"}}'];
        yield 'no key' => ['{"params":{"amount":1999,"currency":"EUR","card_token":"t","return_url":"u","sync":true,"description":"d","metadata":{}}}'];
        yield 'metadata not text' => ['{"key":"zc-x","params":{"amount":1999,"currency":"EUR","card_token":"t","return_url":"u","sync":true,"description":"d","metadata":{"a":1}}}'];
        yield 'an unknown item field' => ['{"key":"zc-x","params":{"amount":1999,"currency":"EUR","card_token":"t","return_url":"u","sync":true,"description":"d","metadata":{},"items":[{"name":"a","quantity":"1","unit_amount":1}]}}'];
    }

    #[DataProvider('unreadablePending')]
    public function testAnUnreadablePendingRequestIsDroppedAndLogged(string $raw): void
    {
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->orderWithPayment('', '', [OrderMeta::PENDING_REQUEST => $raw]);

        $this->processor(self::inline())->process($order, self::TOKEN);

        $this->assertSame([self::KEY], $this->keysSent());
        $this->assertCount(1, $this->log->with('Unreadable pending card fields payment dropped.'));
    }

    public function testAPendingRequestOnAPaidOrderIsDroppedWithoutACall(): void
    {
        $order = $this->orderWithPayment('pay_1', 'succeeded', [OrderMeta::PAID_BY => 'pay_1', OrderMeta::PENDING_REQUEST => '{"key":"zc-x","params":{}}']);

        try {
            $this->processor(self::inline())->process($order, self::TOKEN);
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('This order is paid already.', $e->getMessage());
        }

        $this->assertSame([], $this->api->requests);
        $this->assertSame('', $this->fresh($order)->meta(OrderMeta::PENDING_REQUEST));
    }

    public function testAReplaySendsExactlyTheFirstRequest(): void
    {
        $this->api->serverError('POST /payments')->serverError('POST /payments')->serverError('POST /payments');
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->orderWithLines();
        $this->payAndFail($order);
        $first = (string) $this->creates()[0]->body;

        $this->processor(self::inline(['ROUTABLE_ROUTING_PROFILE' => 'rp_1']))->process($this->fresh($order), self::NEW_TOKEN);

        $this->assertSame($first, (string) $this->creates()[3]->body);
        $this->assertArrayHasKey('items', FakeApi::body($this->creates()[3]));
        $this->assertArrayHasKey('billing_address', FakeApi::body($this->creates()[3]));
        $this->assertArrayHasKey('customer', FakeApi::body($this->creates()[3]));
    }

    // A lost answer replayed after the order's total changed never pays the new total.

    /**
     * Loses the first card fields answer (3 × 5xx) on 19.99, then the order's total becomes 29.99.
     *
     * @param array<string, mixed> ...$answers The next creates' payments (the replay first).
     */
    private function lostThenTotalChanged(array ...$answers): Order
    {
        $this->api->serverError('POST /payments')->serverError('POST /payments')->serverError('POST /payments');
        foreach ($answers as $answer) {
            $this->api->json('POST /payments', $answer);
        }
        $order = $this->order();
        $this->payAndFail($order);

        return $this->setTotal($order, '29.99');
    }

    public function testThePendingRequestCarriesTheOrdersFingerprint(): void
    {
        $this->api->unreachable('POST /payments')->unreachable('POST /payments')->unreachable('POST /payments');
        $order = $this->order();

        $this->payAndFail($order);

        $this->assertSame('1999:EUR', $this->pending($order)['fingerprint']);
    }

    public function testAReplayForAnOldTotalThatSucceededIsNotedForARefundAndTheNewTokenPays(): void
    {
        $order = $this->lostThenTotalChanged(
            FakeApi::payment(['status' => 'succeeded']),
            FakeApi::payment(self::SECOND_PAID + ['amount' => 2999])
        );

        $url = $this->processor(self::inline())->process($order, self::NEW_TOKEN);

        $creates = $this->creates();
        $this->assertCount(5, $creates);
        $this->assertSame([self::KEY, 1999], [$creates[3]->header('Idempotency-Key'), FakeApi::body($creates[3])['amount']]);
        $this->assertSame(['zc-' . self::INSTALL . '-1-' . self::NEW_TOKEN, 2999], [$creates[4]->header('Idempotency-Key'), FakeApi::body($creates[4])['amount']]);
        $this->assertSame(self::SUCCESS_URL, $url);
        $saved = $this->fresh($order);
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAID_BY));
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertContains('pay_1', StatusSync::canceled($saved));
        $this->assertStringContainsString('Refund pay_1 in your Routable dashboard.', $this->noteText($order));
        $this->assertSame(1, substr_count($this->noteText($order), 'approved.'), 'paid once');
        $this->assertSame('', $saved->meta(OrderMeta::PENDING_REQUEST));
    }

    #[DataProvider('inProgress')]
    public function testAReplayForAnOldTotalStillInProgressRefusesWithoutANewPayment(string $status): void
    {
        $order = $this->lostThenTotalChanged(FakeApi::payment(['status' => $status]));

        try {
            $this->processor(self::inline())->process($order, self::NEW_TOKEN);
            $this->fail('No exception.');
        } catch (PaymentException $e) {
            $this->assertSame('An earlier payment for this order is still open. Please try again in about 30 minutes.', $e->getMessage());
        }

        $this->assertCount(4, $this->creates());
        $saved = $this->fresh($order);
        $this->assertFalse(StatusSync::isPaid($saved));
        $this->assertSame('pay_1', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame($status, $saved->meta(OrderMeta::PAYMENT_STATUS));
        $this->assertSame('1999:EUR', $saved->meta(OrderMeta::PAYMENT_FINGERPRINT));
        $this->assertSame('', $saved->meta(OrderMeta::PENDING_REQUEST));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableActionUrls(): iterable
    {
        yield 'not https' => ['http://acs.example/3ds'];
        yield 'script' => ['javascript:alert(1)'];
    }

    #[DataProvider('unusableActionUrls')]
    public function testAReplayForAnOldTotalAskingFor3dsWithoutAnHttpsUrlRefuses(string $url): void
    {
        $order = $this->lostThenTotalChanged(self::action($url));

        $this->expectExceptionMessage('An earlier payment for this order is still open. Please try again in about 30 minutes.');

        try {
            $this->processor(self::inline())->process($order, self::NEW_TOKEN);
        } finally {
            $this->assertCount(4, $this->creates());
        }
    }

    public function testAReplayForAnOldTotalAskingFor3dsSendsTheShopperToFinishIt(): void
    {
        $order = $this->lostThenTotalChanged(self::action('https://acs.example/3ds?old=1'));

        $this->assertSame('https://acs.example/3ds?old=1', $this->processor(self::inline())->process($order, self::NEW_TOKEN));

        $this->assertCount(4, $this->creates());
        $saved = $this->fresh($order);
        $this->assertFalse(StatusSync::isPaid($saved));
        $this->assertSame('pay_1', $saved->meta(OrderMeta::PAYMENT_ID));
        $this->assertSame('requires_action', $saved->meta(OrderMeta::PAYMENT_STATUS));
        $this->assertSame('1999:EUR', $saved->meta(OrderMeta::PAYMENT_FINGERPRINT));
        $this->assertLogLeavesOut(['acs.example']);
    }

    public function testAnOldTotalPaymentThatSucceedsLaterIsNotedAndTheOrderCanBePaid(): void
    {
        $order = $this->lostThenTotalChanged(FakeApi::payment(['status' => 'processing']), FakeApi::payment(self::SECOND_PAID + ['amount' => 2999]));
        try {
            $this->processor(self::inline())->process($order, self::NEW_TOKEN);
        } catch (PaymentException) {
            // Refused, as the test above checks.
        }
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));

        $url = $this->processor(self::inline())->process($this->fresh($order), 'otok_' . str_repeat('3', 24));

        $this->assertSame(self::SUCCESS_URL, $url);
        $saved = $this->fresh($order);
        $this->assertSame('pay_2', $saved->meta(OrderMeta::PAID_BY));
        $this->assertContains('pay_1', StatusSync::canceled($saved));
        $this->assertFalse(StatusSync::wasLetGo($saved));
        $this->assertStringContainsString('Refund pay_1 in your Routable dashboard.', $this->noteText($order));
    }

    public function testAReplayForAnOldTotalThatWasDeclinedLetsTheNewTokenPay(): void
    {
        $order = $this->lostThenTotalChanged(FakeApi::payment(FakeApi::declined()), FakeApi::payment(self::SECOND_PAID + ['amount' => 2999]));

        $this->processor(self::inline())->process($order, self::NEW_TOKEN);

        $this->assertCount(5, $this->creates());
        $this->assertSame('pay_2', $this->fresh($order)->meta(OrderMeta::PAID_BY));
        $this->assertStringNotContainsString('failed', $this->noteText($order));
        $this->assertStringNotContainsString('Refund', $this->noteText($order));
    }

    public function testAReplayForTheSameTotalStillPaysTheOrder(): void
    {
        $this->api->serverError('POST /payments')->serverError('POST /payments')->serverError('POST /payments');
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->order();
        $this->payAndFail($order);

        $this->processor(self::inline())->process($this->fresh($order), self::NEW_TOKEN);

        $this->assertCount(4, $this->creates());
        $this->assertSame('pay_1', $this->fresh($order)->meta(OrderMeta::PAID_BY));
        $this->assertStringNotContainsString('Refund', $this->noteText($order));
    }

    // Logs.

    public function testACheckoutLogsOneTraceAndNothingItMustNotWithEverySwitchOn(): void
    {
        $this->api->json('POST /payments', self::action('https://3ds.example/challenge/abc', ['client_secret' => 'cs_secret', 'customer' => self::CUSTOMER]));

        $this->processor(self::inline([
            'MODULE_PAYMENT_ROUTABLE_DEBUG_LOG' => 'True',
            'MODULE_PAYMENT_ROUTABLE_LOG_REQUESTS' => 'True',
            'MODULE_PAYMENT_ROUTABLE_LOG_RESPONSES' => 'True',
            'MODULE_PAYMENT_ROUTABLE_LOG_WEBHOOKS' => 'True',
        ]))->process($this->order(), self::TOKEN);

        $apiLines = $this->log->with('API ');
        $this->assertCount(2, $apiLines);
        foreach ($apiLines as $line) {
            $this->assertStringContainsString('order_id=1', $line);
        }
        $this->assertStringContainsString('trace=' . LogContext::trace(), $this->logText());
        $this->assertLogLeavesOut([self::TOKEN, 'https://', 'cs_secret', 'ada@example.com', self::INSTALL, 'Order 1', 'shop.example', 'zc_site']);
    }
}
