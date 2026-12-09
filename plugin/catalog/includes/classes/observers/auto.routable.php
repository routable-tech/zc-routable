<?php

/**
 * Pays the order Zen Cart has just created with the module, once the cart is emptied.
 *
 * NOTIFY_HEADER_END_CHECKOUT_PROCESS comes after the order, its emails and the cart's reset, just before Zen Cart's
 * own redirect to checkout_success: the shopper goes where the payment says instead (the payment page, 3-D Secure,
 * the confirming page or the "thank you" page), or, refused, to the order's pay page with why. The order stays
 * "Awaiting payment" until it's paid; nothing here can make a second payment ({@see \Routable\ZenCart\Payments\PaymentProcessor}).
 *
 * Loaded by the webhook too, which isn't a visitor: it's marked as a spider so Zen Cart skips its visitor counting.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/modules/payment/routable/bootstrap.php';

use Routable\ZenCart\Checkout\PageResult;
use Routable\ZenCart\Checkout\ZenUrls;
use Routable\ZenCart\Services;

class zcObserverRoutable extends base
{
    public function __construct()
    {
        global $loaderPrefix, $spider_flag;

        if (isset($loaderPrefix) && 'webhook' === $loaderPrefix) {
            $spider_flag = true;
        }
        if (!defined('MODULE_PAYMENT_ROUTABLE_STATUS') || 'True' !== MODULE_PAYMENT_ROUTABLE_STATUS) {
            return;
        }
        $this->attach($this, ['NOTIFY_HEADER_END_CHECKOUT_PROCESS']);
    }

    public function updateNotifyHeaderEndCheckoutProcess(&$class, $eventID, $insert_id): void
    {
        global $messageStack;

        $module = $GLOBALS['routable'] ?? null;
        if (!$module instanceof routable) {
            return;
        }
        [$cardToken, $method] = $module->submitted();
        unset($_SESSION[routable::SESSION_METHOD]);

        $result = Services::forStore()->placeOrder()->pay((int) $insert_id, $cardToken, $method);
        if (PageResult::REDIRECT !== $result->kind) {
            return;
        }
        if ('' !== $result->message) {
            $messageStack->add_session(ZenUrls::PAGE, $result->message, 'error');
        }
        zen_redirect($result->url);
    }
}
