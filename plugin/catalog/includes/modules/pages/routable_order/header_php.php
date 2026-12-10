<?php

/**
 * The order's page: `step=return` (confirming), `step=pay` (pay again) and `step=done` (thank you), each opened only
 * with the order's key ({@see \Routable\ZenCart\Checkout\OrderPage}). A wrong link looks like no order at all.
 *
 * Paying again posts the form here; Zen Cart checks its securityToken before this runs.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/payment/routable/bootstrap.php';

use Routable\ZenCart\Checkout\CheckoutView;
use Routable\ZenCart\Checkout\OrderPageView;
use Routable\ZenCart\Checkout\PageResult;
use Routable\ZenCart\Checkout\ZenUrls;
use Routable\ZenCart\Services;

$zco_notifier->notify('NOTIFY_HEADER_START_ROUTABLE_ORDER');

// The module's language file and class, as Zen Cart's checkout pages load them.
require_once DIR_WS_CLASSES . 'payment.php';
$payment_modules = new payment('routable');

$routable = Services::forStore();
$routableKey = is_string($_GET['key'] ?? null) ? $_GET['key'] : '';
$routableOrder = $routable->orders()->find(is_numeric($_GET['order'] ?? null) ? (int) $_GET['order'] : 0);
$routableStep = is_string($_GET['step'] ?? null) ? $_GET['step'] : '';
$routablePicked = is_string($_SESSION[routable::SESSION_METHOD] ?? null) ? $_SESSION[routable::SESSION_METHOD] : '';

switch ($routableStep) {
    case 'return':
        $routableResult = $routable->orderPage()->confirm($routableOrder, $routableKey);
        break;
    case 'pay':
        $routableResult = $routable->orderPage()->pay($routableOrder, $routableKey);
        if (PageResult::SHOW === $routableResult->kind && 'POST' === ($_SERVER['REQUEST_METHOD'] ?? '') && null !== $routableOrder) {
            $routableMethod = $routable->view()->method($_POST, $routableOrder->currency());
            if (null === $routableMethod) {
                $messageStack->add(ZenUrls::PAGE, \Routable\ZenCart\Support\Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_CHOOSE_METHOD', 'Please choose how to pay.'), 'error');
                break;
            }
            $routablePicked = $routableMethod;
            $_SESSION[routable::SESSION_METHOD] = $routableMethod;
            $routableOrder->showPaymentMethod($routable->view()->orderTitle($routableMethod));
            $routableToken = is_string($_POST[CheckoutView::TOKEN_FIELD] ?? null) ? $_POST[CheckoutView::TOKEN_FIELD] : '';
            $routableResult = $routable->placeOrder()->pay($routableOrder->id(), $routableToken, $routableMethod);
        }
        break;
    case 'done':
        $routableResult = $routable->orderPage()->done($routableOrder, $routableKey);
        break;
    default:
        $routableResult = PageResult::notFound();
}

if (PageResult::NOT_FOUND === $routableResult->kind || null === $routableOrder) {
    zen_redirect(zen_href_link(FILENAME_PAGE_NOT_FOUND, '', 'SSL'));
}
if (PageResult::REDIRECT === $routableResult->kind) {
    if ('' !== $routableResult->message) {
        $messageStack->add_session(ZenUrls::PAGE, $routableResult->message, 'error');
    }
    zen_redirect($routableResult->url);
}

$routableView = $routable->orderPageView();
$routableContinue = zen_href_link(FILENAME_DEFAULT);
$routableHeading = $routableView->heading('return' === $routableStep ? 'confirming' : $routableStep, $routableOrder);
$routableContent = match ($routableStep) {
    'pay' => $routableView->pay(
        $routableOrder,
        zen_draw_form(OrderPageView::FORM_ID, $routable->urls()->payUrl($routableOrder), 'post', 'id="' . OrderPageView::FORM_ID . '"'),
        $routablePicked
    ),
    'done' => $routableView->done($routableOrder, $routableContinue),
    default => $routableView->confirming($routableOrder, $routableContinue),
};

// Never cached: it follows the payment.
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$breadcrumb->add($routableHeading);

$zco_notifier->notify('NOTIFY_HEADER_END_ROUTABLE_ORDER');
