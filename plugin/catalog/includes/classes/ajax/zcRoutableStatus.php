<?php

/**
 * The confirming page's check: `ajax.php?act=RoutableStatus&method=check&order=…&key=…`.
 *
 * Answers {@see \Routable\ZenCart\Checkout\OrderPage::poll()}: the payment's status and where to go; 404 for a wrong
 * key or any order not placed with the module. Never cached. The secret key never reaches the browser.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/modules/payment/routable/bootstrap.php';

use Routable\ZenCart\Services;

class zcRoutableStatus extends base
{
    /**
     * @return array<string, string>
     */
    public function check(): array
    {
        // The module's language file, for the messages.
        require_once DIR_WS_CLASSES . 'payment.php';
        new payment('routable');

        $services = Services::forStore();
        $key = is_string($_GET['key'] ?? null) ? $_GET['key'] : '';
        $order = $services->orders()->find(is_numeric($_GET['order'] ?? null) ? (int) $_GET['order'] : 0);
        [$status, $body] = $services->orderPage()->poll($order, $key);

        http_response_code($status);
        header('Cache-Control: no-store');
        header('Content-Type: application/json');

        return $body;
    }
}
