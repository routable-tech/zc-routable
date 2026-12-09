<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests;

use Routable\ZenCart\Api\ClientFactory;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Orders\Orders;
use Routable\ZenCart\Payments\OrderLock;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\LogContext;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\Fakes\FakeUrls;
use Routable\ZenCart\Tests\Fakes\MemoryLogSink;
use Routable\ZenCart\Tests\Fakes\MemorySettingsStore;
use Routable\ZenCart\Tests\Fakes\SqliteDatabase;
use Routable\ZenCart\Vendor\Routable\Resource\Payment;

/**
 * A connected store: the database, the API, the log, the settings (Pro, test mode, statuses set as the installer
 * sets them: paid 2, awaiting payment 10, failed 11, refunded 12) and an order of 19.99 EUR placed with the module.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected const INSTALL = 'a1b2c3d4e5f6';
    protected const PAID = 2;
    protected const PENDING = 10;
    protected const FAILED = 11;
    protected const REFUNDED = 12;

    protected SqliteDatabase $db;
    protected FakeApi $api;
    protected MemoryLogSink $log;
    protected MemorySettingsStore $store;
    protected Orders $orders;
    protected FakeUrls $urls;

    protected function setUp(): void
    {
        parent::setUp();
        LogContext::reset();
        $GLOBALS['zc_calls'] = [];
        $this->db = new SqliteDatabase();
        $this->api = new FakeApi();
        $this->log = new MemoryLogSink();
        $this->store = new MemorySettingsStore(self::connected());
        $this->orders = new Orders($this->db);
        $this->urls = new FakeUrls();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['zc_history_hook']);
        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    protected static function connected(): array
    {
        return [
            'MODULE_PAYMENT_ROUTABLE_STATUS' => 'True',
            'MODULE_PAYMENT_ROUTABLE_PAID_STATUS_ID' => (string) self::PAID,
            'MODULE_PAYMENT_ROUTABLE_PENDING_STATUS_ID' => (string) self::PENDING,
            'MODULE_PAYMENT_ROUTABLE_FAILED_STATUS_ID' => (string) self::FAILED,
            'MODULE_PAYMENT_ROUTABLE_REFUNDED_STATUS_ID' => (string) self::REFUNDED,
            'ROUTABLE_ENDPOINT' => 'https://api.example.com',
            'ROUTABLE_SECRET_KEY' => 'sk_test_abc123',
            'ROUTABLE_PUBLIC_KEY' => 'pk_test_' . str_repeat('a', 32),
            'ROUTABLE_ACCOUNT_ID' => 'acct_1',
            'ROUTABLE_ACCOUNT_NAME' => 'Example Shop',
            'ROUTABLE_ACCOUNT_MODE' => 'pro',
            'ROUTABLE_ACCOUNT_LIVEMODE' => 'False',
            'ROUTABLE_INSTALL_ID' => self::INSTALL,
            'ROUTABLE_WEBHOOK_SECRET' => 'whsec_test_secret',
        ];
    }

    /**
     * The settings, with changes by configuration key.
     *
     * @param array<string, string> $changes
     */
    protected function settings(array $changes = []): Settings
    {
        $this->store->values = $changes + $this->store->values;

        return Settings::load($this->store);
    }

    protected function logger(): Logger
    {
        return new Logger($this->settings(), $this->log);
    }

    protected function clients(): ClientFactory
    {
        return new ClientFactory($this->settings(), $this->logger(), $this->api);
    }

    protected function locks(): OrderLock
    {
        return new OrderLock($this->db);
    }

    /**
     * An order placed with the module, awaiting payment.
     *
     * @param array<string, scalar> $fields
     */
    protected function order(array $fields = []): Order
    {
        $order = $this->orders->find($this->db->addOrder($fields + ['orders_status' => self::PENDING]));
        $this->assertNotNull($order);

        return $order;
    }

    /**
     * An order with a current payment.
     *
     * @param array<string, string> $meta
     */
    protected function orderWithPayment(string $paymentId = 'pay_1', string $status = 'requires_payment_method', array $meta = []): Order
    {
        $order = $this->order();
        $order->setMeta(OrderMeta::PAYMENT_ID, $paymentId);
        $order->setMeta(OrderMeta::PAYMENT_STATUS, $status);
        foreach ($meta as $key => $value) {
            $order->setMeta($key, $value);
        }
        $order->save();

        return $this->fresh($order);
    }

    /**
     * The order as saved.
     */
    protected function fresh(Order $order): Order
    {
        $fresh = $this->orders->find($order->id());
        $this->assertNotNull($fresh);

        return $fresh;
    }

    /**
     * A payment of the order (19.99 EUR, made for order 1 of this store).
     *
     * @param array<string, mixed> $override
     */
    protected static function payment(array $override = []): Payment
    {
        return Payment::fromArray(FakeApi::payment($override));
    }

    /**
     * The order's history comments, shopper-visible or not.
     *
     * @return list<string>
     */
    protected function notes(Order $order, bool $hidden = true): array
    {
        $rows = array_filter($this->db->history($order->id()), static fn (array $row): bool => ('-1' === $row['customer_notified']) === $hidden);

        return array_values(array_map(static fn (array $row): string => (string) $row['comments'], $rows));
    }
}
