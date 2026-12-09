<?php

/**
 * The payment's panel on the admin's order page.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Admin;

use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\RefundException;
use Routable\ZenCart\Payments\Refunds;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Payments\Voucher;
use Routable\ZenCart\Support\Money;
use Routable\ZenCart\Support\Text;

/**
 * Zen Cart shows it under "Additional payment options" (the module's `admin_notification()`): the payment that paid
 * the order (or the current one), what's left to refund, the order's refunds (newest first) and, while something is
 * left on a paid order, the refund form. The form posts to Zen Cart's `doRefund` action, which calls the module's
 * `_doRefund()`: {@see self::submit()}. Everything shown is escaped.
 */
final class RefundPanel
{
    public const AMOUNT = 'routable_refund_amount';
    public const REASON = 'routable_refund_reason';

    public function __construct(private readonly Refunds $refunds)
    {
    }

    /**
     * @param string $formOpen   The form's opening tag (Zen Cart's `zen_draw_form()` to the doRefund action).
     * @param string $tokenField Zen Cart's securityToken field.
     */
    public function html(Order $order, string $formOpen, string $tokenField): string
    {
        $currency = $order->currency();
        $paid = StatusSync::isPaid($order);
        $payment = $paid ? $order->meta(OrderMeta::PAID_BY) : $order->meta(OrderMeta::PAYMENT_ID);
        $left = $paid ? $this->refunds->leftToRefund($order) : 0;

        $html = '<div class="routable-admin">';
        $html .= '<p><strong>' . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_ADMIN_PAYMENT', 'Payment')) . ':</strong> ' . self::e('' === $payment ? '-' : $payment)
            . ' (' . self::e($paid ? Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_ADMIN_PAID', 'Paid') : Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_ADMIN_NOT_PAID', 'Not paid')) . ')</p>';
        $html .= self::voucher($order, $paid);
        if ($paid) {
            $html .= '<p>' . self::e(Text::format('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_LEFT', 'Left to refund: %s', self::money($left, $currency))) . '</p>';
        }

        $refunds = $this->refunds->list($order);
        if ([] !== $refunds) {
            $html .= '<table class="table table-condensed"><thead><tr><th>' . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_DATE', 'Date')) . '</th><th>'
                . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_COLUMN_AMOUNT', 'Amount')) . '</th><th>' . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_STATUS', 'Status'))
                . '</th><th>' . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_REASON', 'Reason')) . '</th><th>ID</th></tr></thead><tbody>';
            foreach ($refunds as $refund) {
                $html .= '<tr><td>' . self::e(gmdate('Y-m-d H:i', $refund['created_at'])) . '</td><td>' . self::e(self::money($refund['amount'], $refund['currency']))
                    . '</td><td>' . self::e($refund['status']) . '</td><td>' . self::e($refund['reason']) . '</td><td>' . self::e($refund['refund_id']) . '</td></tr>';
            }
            $html .= '</tbody></table>';
        }

        if ($paid && $left > 0) {
            $html .= $formOpen . $tokenField
                . '<div class="form-group"><label for="' . self::AMOUNT . '">' . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_AMOUNT_LABEL', 'Amount to refund (empty: the rest)')) . '</label>'
                . '<input type="text" class="form-control" name="' . self::AMOUNT . '" id="' . self::AMOUNT . '" inputmode="decimal" placeholder="' . self::e(Money::fromMinor($left, $currency)) . '"></div>'
                . '<div class="form-group"><label for="' . self::REASON . '">' . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_REASON_LABEL', 'Reason (optional)')) . '</label>'
                . '<textarea class="form-control" name="' . self::REASON . '" id="' . self::REASON . '" rows="2" maxlength="500"></textarea></div>'
                . '<button type="submit" class="btn btn-danger">' . self::e(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_BUTTON', 'Refund')) . '</button></form>';
        }

        return $html . '</div>';
    }

    /**
     * Sends the posted refund.
     *
     * @param array<string, mixed> $post
     * @return string What to tell the admin.
     * @throws RefundException With a message for the admin.
     */
    public function submit(Order $order, array $post): string
    {
        $amount = is_string($post[self::AMOUNT] ?? null) ? trim($post[self::AMOUNT]) : '';
        $reason = is_string($post[self::REASON] ?? null) ? trim($post[self::REASON]) : '';
        $this->refunds->refund($order, $amount, $reason);

        return Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_SENT', 'Refund sent.');
    }

    /**
     * The voucher the customer was given to pay with, while the order is unpaid and not failed; '' otherwise. Never
     * its link: opening it here would count as the customer opening it.
     */
    private static function voucher(Order $order, bool $paid): string
    {
        $voucher = Voucher::ofOrder($order);
        if (null === $voucher || $paid || StatusSync::isFailed($order)) {
            return '';
        }

        $html = '<p><strong>' . self::e(Text::format('MODULE_PAYMENT_ROUTABLE_TEXT_ADMIN_VOUCHER', 'Waiting for the customer to pay with %s', $voucher->methodName())) . '</strong></p><ul>';
        if ('' !== $voucher->entity) {
            $html .= '<li>' . self::e(Text::format('MODULE_PAYMENT_ROUTABLE_TEXT_ADMIN_VOUCHER_ENTITY', 'Entity: %s', $voucher->entity)) . '</li>';
        }
        $html .= '<li>' . self::e(Text::format('MODULE_PAYMENT_ROUTABLE_TEXT_ADMIN_VOUCHER_REFERENCE', 'Reference: %s', $voucher->reference)) . '</li>'
            . '<li>' . self::e(Text::format('MODULE_PAYMENT_ROUTABLE_TEXT_ADMIN_VOUCHER_AMOUNT', 'Amount: %s', $voucher->amountText())) . '</li>'
            . '<li>' . self::e(Text::format('MODULE_PAYMENT_ROUTABLE_TEXT_ADMIN_VOUCHER_PAY_BY', 'Pay by: %s', $voucher->payBy())) . '</li>';

        return $html . '</ul>';
    }

    private static function money(int $minor, string $currency): string
    {
        return Money::fromMinor($minor, $currency) . ' ' . $currency;
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
