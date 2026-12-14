<?php

/**
 * The order's page as the shopper sees it.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Checkout;

use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Payments\PaymentProcessor;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Payments\Voucher;
use Routable\ZenCart\Support\Money;
use Routable\ZenCart\Support\Text;

/**
 * - {@see self::confirming()}: a spinner, "This takes a few seconds…" and the browser's checks ({@see OrderPage::poll()}),
 *   which follow the payment; after {@see OrderPage::TIMEOUT} it says it's still confirming and shows a way on: the
 *   order in the account for its customer signed in ({@see Urls::orderUrl()}), else Continue shopping. While the
 *   payment waits on a voucher ({@see Voucher}, e.g. Multibanco) that can still be paid, the details to pay with
 *   come first, with View voucher when its link is our own go link.
 * - {@see self::pay()}: the order's number and total, the methods to pick (as at checkout), the card fields (inline)
 *   and Pay now, in the page's form (Zen Cart's, with its securityToken).
 * - {@see self::done()}: thank you, for a shopper Zen Cart's own page can't show it to.
 * Each starts with the page's styles ({@see CheckoutView::styleHtml()}, assets/css/order.css); the Pay now button shows
 * it's busy once the form is sent (assets/js/pay.js). Never names the gateway ({@see CheckoutView}).
 */
final class OrderPageView
{
    public const FORM_ID = 'routable_pay';

    /**
     * @param ?\Closure(): \DateTimeImmutable $now The time now; the clock unless given (tests).
     */
    public function __construct(private readonly CheckoutView $view, private readonly Urls $urls, private readonly ?\Closure $now = null)
    {
    }

    /**
     * The page's heading.
     */
    public function heading(string $step, Order $order): string
    {
        return match ($step) {
            'pay' => Text::format('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_PAY', 'Pay for order %s', $order->number()),
            'done' => Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_THANKS', 'Thank you'),
            default => Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_CONFIRMING_TITLE', 'Confirming your payment'),
        };
    }

    /**
     * @param string $continue Where the shopper may go once it's taking long.
     */
    public function confirming(Order $order, string $continue): string
    {
        $voucher = $this->voucher($order);
        $config = [
            'statusUrl' => $this->urls->statusUrl($order),
            'interval' => OrderPage::POLL_INTERVAL,
            'timeout' => OrderPage::TIMEOUT,
            'i18n' => [
                'confirming' => '' === $voucher
                    ? Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_CONFIRMING', 'This takes a few seconds. Please keep this page open.')
                    : Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_WAITING', 'Waiting for your payment. This page updates once it arrives.'),
                'error' => Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_CHECKING', 'Checking again…'),
                'stillConfirming' => Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_STILL', 'Your payment is still being confirmed. Your order will update once it is.'),
            ],
        ];

        $orderUrl = $this->urls->orderUrl($order);
        $link = null === $orderUrl
            ? [$continue, Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_CONTINUE', 'Continue shopping')]
            : [$orderUrl, Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_VIEW_ORDER', 'View your order')];

        return $this->view->styleHtml()
            . $voucher
            . '<div class="routable-confirm" data-routable-confirm>'
            . '<span class="routable-confirm__spinner" aria-hidden="true"></span>'
            . '<p class="routable-confirm__message" data-routable-confirm-message role="status" aria-live="polite">' . self::e($config['i18n']['confirming']) . '</p>'
            . '<p class="routable-confirm__link" data-routable-confirm-link hidden><a href="' . self::e($link[0]) . '" class="button">' . self::e($link[1]) . '</a></p>'
            . '</div>'
            . $this->view->confirmHtml($config);
    }

    /**
     * @param string $formOpen The form's opening tag, posting to the pay page.
     * @param string $picked   The method picked before.
     */
    public function pay(Order $order, string $formOpen, string $picked): string
    {
        $html = $this->view->styleHtml()
            . '<div class="routable-pay"><p class="routable-pay__total">' . self::e(Text::format('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_TOTAL', 'Total: %s', self::total($order))) . '</p>';
        $cards = $this->view->offersCardFields();
        if ($cards) {
            $html .= $this->view->cardFieldsHtml('#' . self::FORM_ID);
        }
        $html .= $formOpen;
        foreach ($this->view->selection(PaymentProcessor::MODULE, $picked, $order->currency())['fields'] ?? [] as $field) {
            $html .= '<div class="routable-method">' . $field['field'] . ' <label for="' . self::e($field['tag']) . '">' . $field['title'] . '</label></div>';
        }
        if ($cards) {
            $html .= CheckoutView::tokenInput();
        }

        return $html . '<button type="submit" class="button routable-pay__button" data-routable-pay-button>' . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_PAY_BUTTON', 'Pay now')) . '</button></form></div>'
            . $this->view->payHtml('#' . self::FORM_ID);
    }

    /**
     * @param string $continue Where the shopper goes on.
     */
    public function done(Order $order, string $continue): string
    {
        return $this->view->styleHtml() . '<div class="routable-done"><p class="routable-done__message">' . self::e(Text::format('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_DONE', 'Order %s is paid.', $order->number())) . '</p>'
            . '<p><a href="' . self::e($continue) . '" class="button">' . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_PAGE_CONTINUE', 'Continue shopping')) . '</a></p></div>';
    }

    /**
     * The voucher to pay with, while the order is unpaid, not failed and it can still be paid; '' otherwise.
     */
    private function voucher(Order $order): string
    {
        $voucher = Voucher::ofOrder($order);
        if (null === $voucher || StatusSync::isPaid($order) || StatusSync::isFailed($order) || $voucher->expired(null === $this->now ? new \DateTimeImmutable() : ($this->now)())) {
            return '';
        }

        $rows = [];
        if ('' !== $voucher->entity) {
            $rows[] = [Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_VOUCHER_ENTITY', 'Entity'), $voucher->entity];
        }
        $rows[] = [Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_VOUCHER_REFERENCE', 'Reference'), $voucher->reference];
        $rows[] = [Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_VOUCHER_AMOUNT', 'Amount'), $voucher->amountText()];
        $rows[] = [Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_VOUCHER_PAY_BY', 'Pay by'), $voucher->payBy()];

        $html = '<div class="routable-voucher"><h2>' . self::e(Text::format('MODULE_PAYMENT_ROUTABLE_TEXT_VOUCHER_TITLE', 'Pay with %s', $voucher->methodName())) . '</h2>'
            . '<p>' . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_VOUCHER_INTRO', 'Use these details to pay. Your order will update once your payment arrives.')) . '</p><table class="routable-voucher__details">';
        foreach ($rows as [$label, $value]) {
            $html .= '<tr><th scope="row">' . self::e($label) . '</th><td>' . self::e($value) . '</td></tr>';
        }
        $html .= '</table>';
        if ('' !== $voucher->url) {
            $html .= '<p><a href="' . self::e($voucher->url) . '" class="button" target="_blank" rel="noopener noreferrer">'
                . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_VOUCHER_VIEW', 'View voucher')) . '</a></p>';
        }

        return $html . '</div>';
    }

    private static function total(Order $order): string
    {
        try {
            return Money::fromMinor($order->totalMinor(), $order->currency()) . ' ' . $order->currency();
        } catch (\InvalidArgumentException) {
            return '';
        }
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
