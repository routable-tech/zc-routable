<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Checkout;

use Routable\ZenCart\Checkout\PageResult;
use Routable\ZenCart\Checkout\PlaceOrder;
use Routable\ZenCart\Checkout\ZenUrls;
use Routable\ZenCart\Db\ZenDatabase;
use Routable\ZenCart\Orders\OrderKey;
use Routable\ZenCart\Orders\Orders;
use Routable\ZenCart\Payments\Customers;
use Routable\ZenCart\Payments\PaymentProcessor;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\Fakes\FakeQueryFactory;
use Routable\ZenCart\Tests\Fakes\FakeUrls;
use Routable\ZenCart\Tests\TestCase;

/**
 * Paying the order Zen Cart just created, or again from its pay page: where the shopper goes next.
 */
final class PlaceOrderTest extends TestCase
{
    private const CHECKOUT = 'https://pay.example.com/c/abc';

    /**
     * @param array<string, string> $settings
     */
    private function place(array $settings = []): PlaceOrder
    {
        $options = $this->settings($settings);
        $clients = $this->clients();
        $logger = $this->logger();
        $status = new StatusSync($clients, $this->locks(), $logger, $this->orders, $options, FakeUrls::SITE);
        $processor = new PaymentProcessor($options, $clients, $this->locks(), $status, $this->urls, $logger, new Customers($options, $this->db, FakeUrls::SITE), 'en');

        return new PlaceOrder($this->orders, $processor, $this->urls, $logger);
    }

    private function created(): int
    {
        return $this->order(['payment_module_code' => 'routable'])->id();
    }

    public function testThePaymentPageIsWhereTheShopperGoes(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'requires_payment_method', 'checkout' => ['url' => self::CHECKOUT, 'return_url' => 'https://shop.example/r', 'expires_at' => '2026-12-08T10:05:00Z']]), 201);

        $this->assertEquals(PageResult::redirect(self::CHECKOUT), $this->place()->pay($this->created(), '', ''));
    }

    public function testADeclineSendsTheShopperToPayAgainWithWhy(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(FakeApi::declined('Insufficient funds.')), 201);
        $id = $this->created();

        $result = $this->place(['MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline'])->pay($id, 'otok_' . str_repeat('a', 24), '');

        $this->assertEquals(PageResult::redirect($this->urls->payUrl($this->orders->find($id) ?? $this->fail()), 'Insufficient funds.'), $result);
    }

    public function testAnUnexpectedErrorNeverReachesTheShopper(): void
    {
        $this->api->throws('POST /payments', new \RuntimeException('boom sk_test_abc123'));
        $id = $this->created();

        $result = $this->place()->pay($id, '', '');

        $this->assertSame(PageResult::REDIRECT, $result->kind);
        $this->assertSame($this->urls->payUrl($this->orders->find($id) ?? $this->fail()), $result->url);
        $this->assertStringNotContainsString('boom', $result->message);
        $this->assertNotSame('', $result->message);
        $this->assertCount(1, $this->log->with('Payment could not start'));
        $this->assertCount(0, $this->log->with('sk_test_abc123'));
    }

    public function testAnOrderThatIsNotOursIsNotFound(): void
    {
        $this->assertEquals(PageResult::notFound(), $this->place()->pay(999, '', ''));
        $this->assertEquals(PageResult::notFound(), $this->place()->pay($this->order(['payment_module_code' => 'cod'])->id(), '', ''));
        $this->assertSame([], $this->api->requests);
    }

    /**
     * As Zen Cart places it, in one request over its database (which answers a repeated SELECT from memory): the order
     * is read and given its key when created, then read again to pay. The payment page's ways back carry that key.
     */
    public function testThePaymentsLinksCarryTheKeyGivenEarlierInTheRequest(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'requires_payment_method', 'checkout' => ['url' => self::CHECKOUT, 'return_url' => 'https://shop.example/r', 'expires_at' => '2026-12-08T10:05:00Z']]), 201);
        $db = new ZenDatabase(new FakeQueryFactory($this->db->pdo));
        $orders = new Orders($db);
        $id = $this->created();

        $placed = $orders->find($id) ?? $this->fail();
        $key = OrderKey::issue($placed);
        $placed->save();

        $options = $this->settings();
        $clients = $this->clients();
        $logger = $this->logger();
        $urls = new ZenUrls(FakeUrls::SITE, static fn (string $page, string $params): string => FakeUrls::SITE . 'index.php?main_page=' . $page . '&' . $params, 0);
        $status = new StatusSync($clients, $this->locks(), $logger, $orders, $options, FakeUrls::SITE);
        $processor = new PaymentProcessor($options, $clients, $this->locks(), $status, $urls, $logger, new Customers($options, $db, FakeUrls::SITE), 'en');

        $this->assertEquals(PageResult::redirect(self::CHECKOUT), (new PlaceOrder($orders, $processor, $urls, $logger))->pay($id, '', ''));
        $body = FakeApi::body($this->api->to('POST /payments')[0]);
        $this->assertSame(FakeUrls::SITE . "index.php?main_page=routable_order&step=return&order={$id}&key={$key}", $body['return_url'] ?? null);
        $this->assertSame(FakeUrls::SITE . "index.php?main_page=routable_order&step=pay&order={$id}&key={$key}", $body['cancel_url'] ?? null);
    }
}
