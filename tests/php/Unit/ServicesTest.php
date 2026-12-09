<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit;

use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Services;
use Routable\ZenCart\Tests\Fakes\FakeApi;
use Routable\ZenCart\Tests\TestCase;
use Routable\ZenCart\Vendor\Routable\Webhook;

/**
 * The services wired together, as the store's pages, the webhook and the admin use them.
 */
final class ServicesTest extends TestCase
{
    private const HOOK = 'https://shop.example/routable_webhook.php';

    private function services(): Services
    {
        return new Services($this->db, $this->store, $this->log, $this->urls, self::HOOK, 'fr', $this->api);
    }

    public function testEachServiceIsMadeOnce(): void
    {
        $services = $this->services();

        foreach (['logger', 'clients', 'locks', 'orders', 'customers', 'status', 'processor', 'placeOrder', 'view', 'refunds', 'orderPage', 'orderPageView', 'receiver', 'endpoints', 'connection'] as $name) {
            $this->assertSame($services->{$name}(), $services->{$name}(), $name);
        }
    }

    public function testASignedWebhookSettlesTheOrderThroughTheWiredServices(): void
    {
        $this->api->json('GET /payments/pay_1', FakeApi::payment(['status' => 'succeeded']));
        $order = $this->orderWithPayment('pay_1');
        $body = (string) json_encode([
            'id' => 'evt_1',
            'object' => 'event',
            'type' => 'payment.succeeded',
            'created_at' => '2026-12-08T10:00:00Z',
            'livemode' => false,
            'data' => ['object' => FakeApi::payment(['status' => 'succeeded'])],
        ]);
        $time = time();

        [$status] = $this->services()->receiver()->receive($body, 't=' . $time . ',v1=' . Webhook::computeSignature($time, $body, 'whsec_test_secret'));

        $this->assertSame(200, $status);
        $this->assertTrue(StatusSync::isPaid($this->fresh($order)));
        $this->assertSame(self::PAID, $this->fresh($order)->statusId());
    }

    public function testTheWebhookAddressIsTheStores(): void
    {
        $this->assertSame(self::HOOK, $this->services()->endpoints()->url());
    }

    public function testAReloadReadsTheSettingsAsSavedNow(): void
    {
        $services = $this->services();
        $this->store->values['ROUTABLE_ACCOUNT_NAME'] = 'Renamed';

        $this->assertSame('Example Shop', $services->settings()->get('ACCOUNT_NAME'));
        $this->assertSame('Renamed', $services->reload()->settings()->get('ACCOUNT_NAME'));
        $this->assertNotSame($services->status(), $services->reload()->status());
    }

    public function testThePaymentCarriesTheShoppersLanguageOnThePaymentPage(): void
    {
        $this->api->json('POST /payments', FakeApi::payment(['status' => 'requires_payment_method', 'checkout' => ['url' => 'https://pay.example/c/x', 'return_url' => 'https://shop.example/r', 'expires_at' => '2026-12-08T10:05:00Z']]));
        $order = $this->order();
        $order->setMeta(OrderMeta::ORDER_KEY, str_repeat('a', 32));
        $order->save();

        $this->services()->processor()->process($this->fresh($order));

        $this->assertSame('fr', FakeApi::body($this->api->last())['locale'] ?? null);
    }
}
