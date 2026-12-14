<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Checkout;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\ZenCart\Checkout\ZenUrls;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Orders\OrderKey;
use Routable\ZenCart\Tests\TestCase;

/**
 * The store's links the plugin sends shoppers and Routable to.
 */
final class ZenUrlsTest extends TestCase
{
    private const BASE = 'https://shop.example/store/';

    /**
     * Zen Cart's zen_href_link() as it answers: escaped for HTML.
     */
    private static function link(): \Closure
    {
        return static fn (string $page, string $params): string => self::BASE . 'index.php?main_page=' . $page . ('' === $params ? '' : '&amp;' . str_replace('&', '&amp;', $params));
    }

    private function keyedOrder(int $customer = 7): Order
    {
        $order = $this->order(['customers_id' => (string) $customer]);
        OrderKey::issue($order);
        $order->save();

        return $this->fresh($order);
    }

    public function testTheOrdersPagesCarryItsIdAndKeyUnescaped(): void
    {
        $order = $this->keyedOrder();
        $key = OrderKey::issue($order);
        $urls = new ZenUrls(self::BASE, self::link(), 0);
        $id = $order->id();

        $this->assertSame(self::BASE . "index.php?main_page=routable_order&step=return&order={$id}&key={$key}", $urls->returnUrl($order));
        $this->assertSame(self::BASE . "index.php?main_page=routable_order&step=pay&order={$id}&key={$key}", $urls->payUrl($order));
        $this->assertSame(self::BASE . "ajax.php?act=RoutableStatus&method=check&order={$id}&key={$key}", $urls->statusUrl($order));
        $this->assertSame(self::BASE, $urls->site());
        $this->assertSame(self::BASE . 'routable_webhook.php', $urls->webhook());
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function thanks(): iterable
    {
        yield 'the shopper signed in as the order\'s customer' => [7, 7, 'checkout_success'];
        yield 'no one signed in (a lost session, another browser)' => [0, 7, 'done'];
        yield 'someone else signed in' => [8, 7, 'done'];
        yield 'an order without a customer' => [0, 0, 'done'];
    }

    #[DataProvider('thanks')]
    public function testTheThankYouPageIsZenCartsOnlyForTheOrdersSignedInCustomer(int $session, int $customer, string $want): void
    {
        $order = $this->keyedOrder($customer);
        $key = OrderKey::issue($order);

        $url = (new ZenUrls(self::BASE, self::link(), $session))->success($order);

        $this->assertSame(
            'checkout_success' === $want
                ? self::BASE . 'index.php?main_page=checkout_success'
                : self::BASE . 'index.php?main_page=routable_order&step=done&order=' . $order->id() . '&key=' . $key,
            $url
        );
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function orderPages(): iterable
    {
        yield 'the shopper signed in as the order\'s customer' => [7, 7, true];
        yield 'no one signed in (a guest, a lost session)' => [0, 7, false];
        yield 'someone else signed in' => [8, 7, false];
        yield 'an order without a customer' => [0, 0, false];
    }

    #[DataProvider('orderPages')]
    public function testTheOrderIsShownInTheAccountOnlyToItsSignedInCustomer(int $session, int $customer, bool $shown): void
    {
        $order = $this->keyedOrder($customer);

        $url = (new ZenUrls(self::BASE, self::link(), $session))->orderUrl($order);

        $this->assertSame($shown ? self::BASE . 'index.php?main_page=account_history_info&order_id=' . $order->id() : null, $url);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool, string}>
     */
    public static function bases(): iterable
    {
        $catalog = ['HTTP_SERVER' => 'http://shop.example', 'HTTPS_SERVER' => 'https://shop.example', 'DIR_WS_CATALOG' => '/', 'DIR_WS_HTTPS_CATALOG' => '/'];
        yield 'the store on https' => [$catalog + ['ENABLE_SSL' => 'true'], false, 'https://shop.example/'];
        yield 'the store on http' => [$catalog + ['ENABLE_SSL' => 'false'], false, 'http://shop.example/'];
        yield 'in a folder' => [['ENABLE_SSL' => 'true', 'HTTPS_SERVER' => 'https://shop.example/', 'DIR_WS_HTTPS_CATALOG' => '/store/'], false, 'https://shop.example/store/'];
        yield 'no https folder: the catalog\'s' => [['ENABLE_SSL' => 'true', 'HTTPS_SERVER' => 'https://shop.example', 'DIR_WS_CATALOG' => '/store/'], false, 'https://shop.example/store/'];

        $admin = ['HTTP_SERVER' => 'https://admin.example', 'HTTP_CATALOG_SERVER' => 'http://shop.example', 'HTTPS_CATALOG_SERVER' => 'https://shop.example', 'DIR_WS_CATALOG' => '/', 'DIR_WS_HTTPS_CATALOG' => '/'];
        yield 'from the admin, the store on https' => [$admin + ['ENABLE_SSL_CATALOG' => 'true'], true, 'https://shop.example/'];
        yield 'from the admin, the store on http' => [$admin + ['ENABLE_SSL_CATALOG' => 'false'], true, 'http://shop.example/'];
    }

    /**
     * @param array<string, string> $constants
     */
    #[DataProvider('bases')]
    public function testTheStoresAddressIsTheSameFromTheStoreAndTheAdmin(array $constants, bool $admin, string $want): void
    {
        $this->assertSame($want, ZenUrls::base($constants, $admin));
    }
}
