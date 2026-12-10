<?php

/**
 * The order's own pages: confirming a payment, paying again, and the browser's status check.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Checkout;

use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Orders\OrderKey;
use Routable\ZenCart\Payments\OrderLock;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\Outcome;
use Routable\ZenCart\Payments\PaymentProcessor;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Payments\Voucher;

/**
 * Only an order placed with this module, opened with its key ({@see OrderKey}), is found; anything else is not found,
 * never saying whether the order exists.
 *
 * - {@see self::confirm()}, the payment page's and 3-D Secure's way back (`return_url`): the payment is read server
 *   side ({@see StatusSync::refreshPayment()}); approved → the "thank you" page; failed, or let go because the order's
 *   total changed ({@see StatusSync::wasLetGo()}) → the pay page with why; otherwise the page shows and keeps checking.
 *   No answer from the API shows the page too.
 * - {@see self::pay()}, the order's page to pay again (after a decline, the payment page's `cancel_url`): paid → the
 *   "thank you" page; a payment being decided, or a voucher to pay (which it shows) → the confirming page; else it shows.
 *   One left at PayPal or the bank shows too: paying again goes back to it ({@see \Routable\ZenCart\Payments\PaymentProcessor}).
 * - {@see self::poll()}, what the confirming page checks: `{status: approved|failed|action|pending, redirect?,
 *   message?}`; the API is asked at most once every {@see self::THROTTLE} seconds per order, the saved status answers
 *   in between. The secret key never reaches the browser.
 */
final class OrderPage
{
    /** Seconds between two API calls for one order's check. */
    public const THROTTLE = 3;

    /** Milliseconds between the browser's checks. */
    public const POLL_INTERVAL = 5000;

    /** Milliseconds before "still confirming". */
    public const TIMEOUT = 120000;

    /** What the confirming page follows to its end, with nothing for the shopper to do here. */
    private const FOLLOWED = ['processing', 'requires_capture', 'partially_paid'];

    public function __construct(
        private readonly StatusSync $status,
        private readonly OrderLock $locks,
        private readonly Urls $urls,
    ) {
    }

    public function confirm(?Order $order, string $key): PageResult
    {
        if (!self::opens($order, $key)) {
            return PageResult::notFound();
        }
        $saved = $this->status->savedOutcome($order);
        if (Outcome::Approved === $saved) {
            return PageResult::redirect($this->urls->success($order));
        }
        if (Outcome::Failed === $saved && StatusSync::isFailed($order)) {
            // Failed for good already: nothing to ask.
            return PageResult::redirect($this->urls->payUrl($order), StatusSync::declinedMessage());
        }
        $payment = $this->status->refreshPayment($order);
        $outcome = null === $payment ? $this->status->savedOutcome($order) : StatusSync::outcomeOn($order, $payment);

        if (Outcome::Approved === $outcome) {
            return PageResult::redirect($this->urls->success($order));
        }
        if (null === $payment && StatusSync::wasLetGo($order)) {
            return PageResult::redirect($this->urls->payUrl($order), StatusSync::letGoMessage());
        }
        if (Outcome::Failed === $outcome) {
            return PageResult::redirect($this->urls->payUrl($order), null === $payment ? StatusSync::declinedMessage() : StatusSync::messageOf($payment));
        }

        return PageResult::show();
    }

    public function pay(?Order $order, string $key): PageResult
    {
        if (!self::opens($order, $key)) {
            return PageResult::notFound();
        }
        if (StatusSync::isPaid($order)) {
            return PageResult::redirect($this->urls->success($order));
        }
        $status = $order->meta(OrderMeta::PAYMENT_STATUS);
        $voucher = 'requires_action' === $status ? Voucher::ofOrder($order) : null;
        if (in_array($status, self::FOLLOWED, true) || (null !== $voucher && !$voucher->expired(new \DateTimeImmutable()))) {
            return PageResult::redirect($this->urls->returnUrl($order));
        }

        return PageResult::show();
    }

    /**
     * The order's own "thank you" page, for a shopper Zen Cart's can't show it to: only once paid, else the confirming
     * page, which follows the payment.
     */
    public function done(?Order $order, string $key): PageResult
    {
        if (!self::opens($order, $key)) {
            return PageResult::notFound();
        }

        return StatusSync::isPaid($order) ? PageResult::show() : PageResult::redirect($this->urls->returnUrl($order));
    }

    /**
     * @return array{int, array<string, string>} The HTTP status and the JSON body.
     */
    public function poll(?Order $order, string $key): array
    {
        if (!self::opens($order, $key)) {
            return [404, ['code' => 'not_found']];
        }
        $payment = null;
        if (Outcome::Approved !== $this->status->savedOutcome($order) && $this->locks->acquire($order->id(), self::THROTTLE, OrderLock::POLL)) {
            $payment = $this->status->refreshPayment($order);
        }
        $outcome = null === $payment ? $this->status->savedOutcome($order) : StatusSync::outcomeOn($order, $payment);
        $letGo = null === $payment && StatusSync::wasLetGo($order);
        if ($letGo) {
            $outcome = Outcome::Failed;
        }

        $data = ['status' => $outcome->value];
        switch ($outcome) {
            case Outcome::Approved:
                $data['redirect'] = $this->urls->success($order);
                break;
            case Outcome::Failed:
                // The confirming page sends the shopper on to pay again, with why.
                $data['redirect'] = $this->urls->returnUrl($order);
                if ($letGo) {
                    $data['message'] = StatusSync::letGoMessage();
                } elseif (null !== $payment) {
                    $data['message'] = StatusSync::messageOf($payment);
                }
                break;
            case Outcome::Action:
                $url = $payment?->nextAction?->url;
                $data = is_string($url) && str_starts_with($url, 'https://') ? $data + ['redirect' => $url] : ['status' => Outcome::Pending->value];
                break;
            default:
                break;
        }

        return [200, $data];
    }

    /**
     * @phpstan-assert-if-true Order $order
     */
    private static function opens(?Order $order, string $key): bool
    {
        return null !== $order && PaymentProcessor::MODULE === $order->paymentModule() && OrderKey::matches($order, $key);
    }
}
