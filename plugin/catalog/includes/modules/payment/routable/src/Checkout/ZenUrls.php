<?php

/**
 * The store's addresses, as Zen Cart builds them.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Checkout;

use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Payments\OrderMeta;

/**
 * - The order's page ({@see self::PAGE}): `step=return` (confirming), `step=pay` (pay again) and `step=done` (thank
 *   you, when Zen Cart's own can't show), each with the order's ID and key.
 * - The browser's check: Zen Cart's `ajax.php`, `act=RoutableStatus&method=check`.
 * - Zen Cart's `checkout_success` page only for the order's customer signed in in this browser; it needs a signed-in
 *   customer and shows their latest order, so anyone else (a lost session, another browser) gets the order's own.
 *   The same goes for the order in their account (`account_history_info`), which only its customer can open.
 * - The webhook: {@see self::WEBHOOK_FILE} in the store's folder, copied there when the module is installed.
 *
 * The store's address is the same from the store and the admin ({@see self::base()}): payments carry it, and a
 * webhook only touches orders whose payments carry this store's.
 */
final class ZenUrls implements Urls
{
    public const PAGE = 'routable_order';
    public const WEBHOOK_FILE = 'routable_webhook.php';
    public const STATUS_ACT = 'RoutableStatus';

    /**
     * @param \Closure(string, string): string $link Zen Cart's `zen_href_link()` for a page and its parameters.
     * @param int $sessionCustomer The customer signed in in this browser, 0 for none.
     */
    public function __construct(
        private readonly string $base,
        private readonly \Closure $link,
        private readonly int $sessionCustomer,
    ) {
    }

    /**
     * The store's links, from Zen Cart's configuration and session.
     */
    public static function forStore(): self
    {
        $names = ['HTTP_SERVER', 'HTTPS_SERVER', 'ENABLE_SSL', 'HTTP_CATALOG_SERVER', 'HTTPS_CATALOG_SERVER', 'ENABLE_SSL_CATALOG', 'DIR_WS_CATALOG', 'DIR_WS_HTTPS_CATALOG'];
        $constants = [];
        foreach ($names as $name) {
            if (defined($name)) {
                $constants[$name] = (string) constant($name);
            }
        }
        $admin = defined('IS_ADMIN_FLAG') && true === constant('IS_ADMIN_FLAG');
        $base = self::base($constants, $admin);
        $link = $admin || !function_exists('zen_href_link')
            ? static fn (string $page, string $params): string => $base . 'index.php?main_page=' . $page . ('' === $params ? '' : '&' . $params)
            : static fn (string $page, string $params): string => (string) zen_href_link($page, $params, 'SSL', false);
        $customer = isset($_SESSION['customer_id']) && is_numeric($_SESSION['customer_id']) ? (int) $_SESSION['customer_id'] : 0;

        return new self($base, $link, $customer);
    }

    /**
     * The store's address, ending in `/`.
     *
     * @param array<string, string> $c Zen Cart's configuration constants.
     * @param bool $admin Whether these are the admin's (which name the store's differently).
     */
    public static function base(array $c, bool $admin): string
    {
        $ssl = 'true' === ($c[$admin ? 'ENABLE_SSL_CATALOG' : 'ENABLE_SSL'] ?? 'false');
        $server = $admin
            ? ($ssl ? ($c['HTTPS_CATALOG_SERVER'] ?? '') : ($c['HTTP_CATALOG_SERVER'] ?? ''))
            : ($ssl ? ($c['HTTPS_SERVER'] ?? '') : ($c['HTTP_SERVER'] ?? ''));
        $folder = $ssl && '' !== ($c['DIR_WS_HTTPS_CATALOG'] ?? '') ? $c['DIR_WS_HTTPS_CATALOG'] : ($c['DIR_WS_CATALOG'] ?? '/');

        return rtrim($server, '/') . '/' . ltrim(rtrim($folder, '/') . '/', '/');
    }

    public function success(Order $order): string
    {
        if ($this->sessionCustomer > 0 && $this->sessionCustomer === $order->customerId()) {
            return $this->link('checkout_success', '');
        }

        return $this->page($order, 'done');
    }

    public function orderUrl(Order $order): ?string
    {
        if ($this->sessionCustomer <= 0 || $this->sessionCustomer !== $order->customerId()) {
            return null;
        }

        return $this->link('account_history_info', http_build_query(['order_id' => $order->id()]));
    }

    public function returnUrl(Order $order): string
    {
        return $this->page($order, 'return');
    }

    public function payUrl(Order $order): string
    {
        return $this->page($order, 'pay');
    }

    public function statusUrl(Order $order): string
    {
        return $this->base . 'ajax.php?' . http_build_query(['act' => self::STATUS_ACT, 'method' => 'check', 'order' => $order->id(), 'key' => $order->meta(OrderMeta::ORDER_KEY)]);
    }

    public function site(): string
    {
        return $this->base;
    }

    /**
     * Where Routable sends this store's webhooks.
     */
    public function webhook(): string
    {
        return $this->base . self::WEBHOOK_FILE;
    }

    private function page(Order $order, string $step): string
    {
        return $this->link(self::PAGE, http_build_query(['step' => $step, 'order' => $order->id(), 'key' => $order->meta(OrderMeta::ORDER_KEY)]));
    }

    /**
     * A page's link, unescaped: zen_href_link() answers for HTML (`&amp;`).
     */
    private function link(string $page, string $params): string
    {
        return html_entity_decode(($this->link)($page, $params), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
