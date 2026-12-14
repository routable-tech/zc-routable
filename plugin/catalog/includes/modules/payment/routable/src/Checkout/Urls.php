<?php

/**
 * The store's addresses the plugin sends shoppers to.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Checkout;

use Routable\ZenCart\Orders\Order;

/**
 * Zen Cart's links in the store ({@see ZenUrls}); fixed strings in the tests.
 */
interface Urls
{
    /**
     * The order's "thank you" page.
     */
    public function success(Order $order): string;

    /**
     * Where the payment page and 3-D Secure send the shopper back: the confirming page (the payment's `return_url`).
     */
    public function returnUrl(Order $order): string;

    /**
     * The order's page to pay again (the payment page's `cancel_url`, and after a decline).
     */
    public function payUrl(Order $order): string;

    /**
     * The order in the shopper's account (Zen Cart's `account_history_info`), only for its customer signed in in this
     * browser; null for anyone else (a guest, a lost session), who has no account page to see it in.
     */
    public function orderUrl(Order $order): ?string;

    /**
     * The status the confirming page checks, by the browser.
     */
    public function statusUrl(Order $order): string;

    /**
     * The store's address, as payments carry it in `metadata.zc_site`.
     */
    public function site(): string;
}
