<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Fakes;

use Routable\ZenCart\Checkout\Urls;
use Routable\ZenCart\Orders\Order;

/**
 * Fixed addresses that name the order.
 */
final class FakeUrls implements Urls
{
    public const SITE = 'https://shop.example/';

    public function success(Order $order): string
    {
        return self::SITE . 'index.php?main_page=checkout_success';
    }

    public function returnUrl(Order $order): string
    {
        return self::SITE . 'index.php?main_page=routable_order&step=return&order=' . $order->id();
    }

    public function payUrl(Order $order): string
    {
        return self::SITE . 'index.php?main_page=routable_order&step=pay&order=' . $order->id();
    }

    public function statusUrl(Order $order): string
    {
        return self::SITE . 'ajax.php?act=RoutableStatus&method=check&order=' . $order->id();
    }

    public function site(): string
    {
        return self::SITE;
    }
}
