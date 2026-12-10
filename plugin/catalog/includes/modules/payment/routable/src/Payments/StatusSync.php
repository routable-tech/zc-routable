<?php

/**
 * Applies a payment's status to its order.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

use Routable\ZenCart\Api\ClientFactory;
use Routable\ZenCart\Api\NotConnectedException;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Orders\Orders;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\LogContext;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Support\Money;
use Routable\ZenCart\Support\Text;
use Routable\ZenCart\Vendor\Routable\Enum\PaymentStatus;
use Routable\ZenCart\Vendor\Routable\Exception\ApiException;
use Routable\ZenCart\Vendor\Routable\Exception\RoutableException;
use Routable\ZenCart\Vendor\Routable\Resource\Payment;

/**
 * The one place an order's status follows a payment: used by the card fields' answer, the status check, the
 * confirming page and the webhook. Idempotent and safe in any order (webhooks come at least once, unordered):
 * - the order's current payment ({@see OrderMeta::PAYMENT_ID}) moves it; an earlier one of its payments
 *   ({@see OrderMeta::CANCELED_PAYMENTS}) that succeeded anyway pays an unpaid order (the money was taken) and
 *   becomes the current one, the one it replaces listed as earlier (and cancelled while still open); on a paid order
 *   it's noted for the merchant to refund in the dashboard; any other outcome of an earlier payment changes nothing;
 * - an untracked payment (its create answer lost) is taken as an earlier one by {@see self::adopt()} when the API
 *   says it was made for this order of this store;
 * - a payment only pays an order whose total and currency are its amount and currency now ({@see self::pays()}): one
 *   that succeeded for another total is listed as earlier and noted once for a refund, and the order stays unpaid
 *   with no current payment, so the shopper can pay the new total ({@see self::wasLetGo()});
 * - approved: the order is marked paid once ({@see OrderMeta::PAID_BY}, the paid status), never twice;
 * - failed: the failed status, the reason noted, only while the order isn't paid;
 * - both under the {@see OrderLock::STATUS} lock with the order read again first, and only while the payment is still
 *   the stored order's current one; an approval left undone (lock busy, or the order changed meanwhile) makes
 *   {@see self::sync()} and {@see self::adopt()} throw {@see OrderBusyException}, so the webhook is delivered again;
 * - always saves {@see OrderMeta::PAYMENT_STATUS} and the livemode of the current payment.
 *
 * `requires_capture` waits: the API captures right after approval, and a capture that keeps failing ends the
 * payment `failed`, so the order is paid only on `succeeded`. Notes are for the admin only; the shopper sees the
 * status.
 */
final class StatusSync
{
    private const MAX_MESSAGE = 255;
    private const STATUS_LOCK_TTL = 30;
    private const EARLIER_KEPT = 20;

    /** Whether an approval was left undone in this call. */
    private bool $deferred = false;

    /** Why the last {@see self::sync()} or {@see self::adopt()} changed nothing; '' when it applied the payment. */
    private string $leftAlone = '';

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly OrderLock $locks,
        private readonly Logger $logger,
        private readonly Orders $orders,
        private readonly Settings $settings,
        private readonly string $site,
    ) {
    }

    /**
     * Applies a payment the caller already has (from the API or a verified webhook).
     */
    public function apply(Order $order, Payment $payment): Outcome
    {
        $outcome = self::outcomeOn($order, $payment);
        if ($payment->id !== $order->meta(OrderMeta::PAYMENT_ID)) {
            return $this->applyEarlier($order, $payment, $outcome);
        }
        if (Outcome::Approved === $outcome && !self::isPaid($order) && !self::pays($order, $payment)) {
            return $this->letGo($order, $payment);
        }

        $order->setMeta(OrderMeta::PAYMENT_STATUS, self::statusValue($payment));
        $order->setMeta(OrderMeta::LIVEMODE, $payment->livemode ? 'yes' : 'no');
        if (Outcome::Approved === $outcome || Outcome::Failed === $outcome) {
            $order->deleteMeta(OrderMeta::CHECKOUT_URL); // Nothing left to pay there.
        }
        $order->save();

        if (Outcome::Approved === $outcome && !self::isPaid($order)) {
            $this->transition($order, $payment, $outcome);
        } elseif (Outcome::Failed === $outcome && self::isPaid($order)) {
            $this->logger->warning('A payment failed on a paid order; the order is unchanged.', self::context($order, $payment));
        } elseif (Outcome::Failed === $outcome && !self::isFailed($order)) {
            $this->transition($order, $payment, $outcome);
        } elseif (Outcome::Action === $outcome && null !== ($voucher = Voucher::ofPayment($payment))) {
            $this->keepVoucher($order, $payment, $voucher);
        } elseif (self::partlyPaid($payment) && !self::isPaid($order)) {
            $this->keepPartly($order, $payment);
        }

        return $outcome;
    }

    /**
     * Keeps the voucher the payment waits on, and notes it (the shopper never sees the note) whenever it's new or
     * changed. The order's status stays: Zen Cart never cancels an unpaid order, so it waits for the payment. Under the
     * status lock with the order read again, and only while the payment is the order's current one and it isn't paid
     * or failed; a busy lock leaves it to the request already applying a status (the next status check keeps it).
     */
    private function keepVoucher(Order $order, Payment $payment, Voucher $voucher): void
    {
        $orderId = $order->id();
        if (!$this->locks->acquire($orderId, self::STATUS_LOCK_TTL, OrderLock::STATUS)) {
            $this->logger->info('Voucher left to the request already applying the order status.', self::context($order, $payment));

            return;
        }

        try {
            $latest = $this->orders->find($orderId) ?? $order;
            if (self::isPaid($latest) || self::isFailed($latest) || $latest->meta(OrderMeta::PAYMENT_ID) !== $payment->id) {
                return;
            }
            $json = $voucher->json();
            if ($latest->meta(OrderMeta::VOUCHER) === $json) {
                return;
            }
            foreach ([$order, $latest] as $copy) {
                $copy->setMeta(OrderMeta::VOUCHER, $json);
            }
            $latest->save();
            $order->save();
            $latest->note(self::voucherNote($payment->id, $voucher));
            $this->logger->info('Order waits on a voucher.', self::context($order, $payment));
        } finally {
            $this->locks->release($orderId, OrderLock::STATUS);
        }
    }

    /**
     * Notes what a partly paid payment received and still lacks (the shopper never sees it), whenever that's new or
     * changed, while the customer can pay the rest. An order failed meanwhile (its payment expired before the coins
     * came) goes back to pending: it's waiting on them again. An earlier payment of the order changes nothing but the
     * note. Under the status lock with the order read again, as {@see self::keepVoucher()}; when another request holds
     * it, it's left for a retry ({@see self::settled()}).
     */
    private function keepPartly(Order $order, Payment $payment): void
    {
        $orderId = $order->id();
        if (!$this->locks->acquire($orderId, self::STATUS_LOCK_TTL, OrderLock::STATUS)) {
            $this->deferred = true;
            $this->logger->info('Partly paid order left to the request already applying the order status.', self::context($order, $payment));

            return;
        }

        try {
            $latest = $this->orders->find($orderId) ?? $order;
            $current = $order->meta(OrderMeta::PAYMENT_ID) === $payment->id;
            if ($current && (self::isPaid($latest) || $latest->meta(OrderMeta::PAYMENT_ID) !== $payment->id)) {
                return;
            }
            $received = self::rawInt($payment, 'amount_received');
            $remaining = self::rawInt($payment, 'amount_remaining');
            $seen = $payment->id . ':' . $received . '/' . $remaining;
            $failed = $current && self::isFailed($latest);
            if (!$failed && $latest->meta(OrderMeta::PARTLY_PAID) === $seen) {
                return;
            }
            foreach ([$order, $latest] as $copy) {
                $copy->setMeta(OrderMeta::PARTLY_PAID, $seen);
                if ($current) {
                    $copy->deleteMeta(OrderMeta::FAILED);
                }
            }
            $latest->save();
            $order->save();
            $text = static fn (int $minor): string => Money::fromMinor($minor, $payment->currency) . ' ' . $payment->currency;
            $note = !$current ? sprintf(
                'Routable payment %1$s, replaced by another on this order, received %2$s of %3$s in crypto. Settle it with the customer.',
                $payment->id,
                $text($received),
                $text($payment->amount),
            ) : sprintf(
                'Routable payment %1$s is partly paid: %2$s of %3$s received, %4$s remaining. The customer can pay the rest in crypto on the payment page for 3 days from the first coins; after that, settle it with them.',
                $payment->id,
                $text($received),
                $text($payment->amount),
                $text($remaining),
            );
            if ($failed) {
                $latest->changeStatus($this->settings->statusId(Settings::PENDING_STATUS_ID), $note);
            } else {
                $latest->note($note);
            }
            $this->logger->info('Order partly paid in crypto.', self::context($order, $payment));
        } finally {
            $this->locks->release($orderId, OrderLock::STATUS);
        }
    }

    /**
     * Whether crypto worth less than the price arrived (`partially_paid`), read from the API's answer so an SDK from
     * before the status knows it too.
     */
    private static function partlyPaid(Payment $payment): bool
    {
        return 'partially_paid' === ($payment->raw['status'] ?? null);
    }

    /**
     * The payment's status as the API sent it: a status the SDK doesn't know is kept by name, not as `unknown`.
     */
    private static function statusValue(Payment $payment): string
    {
        $raw = $payment->raw['status'] ?? null;

        return \is_string($raw) && '' !== $raw ? $raw : $payment->status->value;
    }

    /**
     * An integer field of the API's answer the SDK may not know yet; 0 when it's missing.
     */
    private static function rawInt(Payment $payment, string $field): int
    {
        $v = $payment->raw[$field] ?? null;

        return \is_int($v) ? $v : 0;
    }

    /**
     * The history note for a voucher: what the shopper was given to pay with.
     */
    private static function voucherNote(string $paymentId, Voucher $voucher): string
    {
        if ('' === $voucher->entity) {
            return sprintf('Waiting for the customer to pay Routable payment %1$s with %2$s: reference %3$s, %4$s, by %5$s.', $paymentId, $voucher->methodName(), $voucher->reference, $voucher->amountText(), $voucher->payBy());
        }

        return sprintf('Waiting for the customer to pay Routable payment %1$s with %2$s: entity %3$s, reference %4$s, %5$s, by %6$s.', $paymentId, $voucher->methodName(), $voucher->entity, $voucher->reference, $voucher->amountText(), $voucher->payBy());
    }

    /**
     * Retrieves a payment the order never tracked (its create answer was lost) and, when the API says it was made for
     * this order of this store and it succeeded, applies it as an earlier payment. Anything else changes nothing.
     *
     * @throws RoutableException     The API didn't answer (the webhook is retried).
     * @throws NotConnectedException No saved connection.
     * @throws OrderBusyException    An approval was left undone (the webhook is retried).
     */
    public function adopt(Order $order, string $paymentId): Outcome
    {
        $this->deferred = false;
        $this->leftAlone = '';
        $payment = $this->retrieve($order, $paymentId);
        if (!$this->madeFor($order, $payment->metadata)) {
            $this->logger->warning("Untracked payment left: the API says it is not this order's.", self::context($order, $payment));
            $this->leftAlone = 'not_this_order';

            return Outcome::Pending;
        }
        $outcome = self::outcomeOf($payment);
        if (Outcome::Approved !== $outcome) {
            $this->logger->info('Untracked payment of the order left: it did not succeed.', self::context($order, $payment));
            $this->leftAlone = 'not_succeeded';

            return $outcome;
        }

        $this->logger->warning('An untracked payment of the order succeeded.', self::context($order, $payment));
        self::listEarlier($order, $payment->id);
        $order->save();

        return $this->settled($this->applyEarlier($order, $payment, $outcome));
    }

    /**
     * Whether a payment pays the order: its amount and currency are the order's total and currency now.
     */
    public static function pays(Order $order, Payment $payment): bool
    {
        try {
            return Idempotency::fingerprint($order->totalMinor(), $order->currency()) === Idempotency::fingerprint($payment->amount, $payment->currency);
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Whether a payment's metadata says it was made for this order of this store.
     *
     * @param array<mixed> $metadata
     */
    public function madeFor(Order $order, array $metadata): bool
    {
        return (string) $order->id() === ($metadata['zc_order_id'] ?? null) && $this->site === ($metadata['zc_site'] ?? null);
    }

    /**
     * Whether the payment the shopper last made was let go ({@see self::letGo()}): nothing will confirm it, so the
     * confirming page and the status check send the shopper to pay again.
     */
    public static function wasLetGo(Order $order): bool
    {
        if (self::isPaid($order) || '' !== $order->meta(OrderMeta::PAYMENT_ID)) {
            return false;
        }
        $earlier = self::canceled($order);
        $last = end($earlier);

        return false !== $last && in_array($last, explode(',', $order->meta(OrderMeta::REFUND_NOTED)), true);
    }

    /**
     * What the shopper is told when their payment was let go.
     */
    public static function letGoMessage(): string
    {
        return Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_TOTAL_CHANGED', 'Your order total changed. Please pay again.');
    }

    /**
     * GET the order's current payment, then {@see self::apply()}. A paid order answers Approved without a call, and
     * so does a payment last seen failed for good, as Failed.
     */
    public function refresh(Order $order): Outcome
    {
        if (self::isPaid($order)) {
            return Outcome::Approved;
        }
        if (Outcome::Failed === $this->savedOutcome($order) && self::isFailed($order)) {
            return Outcome::Failed;
        }
        $payment = $this->refreshPayment($order);

        return null === $payment ? Outcome::Pending : self::outcomeOn($order, $payment);
    }

    /**
     * Like {@see self::refresh()}, handing back the payment read (for `next_action.url` and the decline message).
     *
     * @return Payment|null Null with no payment, no answer (logged), or a payment let go.
     */
    public function refreshPayment(Order $order): ?Payment
    {
        $paymentId = $order->meta(OrderMeta::PAYMENT_ID);
        if ('' === $paymentId) {
            return null;
        }
        try {
            $payment = $this->retrieve($order, $paymentId);
        } catch (NotConnectedException) {
            $this->logger->warning('Payment not checked: no saved connection.', ['order_id' => $order->id()]);

            return null;
        } catch (RoutableException $e) {
            $this->logger->warning('Payment not checked: the API did not answer.', self::errorContext($order, $paymentId, $e));

            return null;
        }
        $this->apply($order, $payment);

        return $payment->id === $order->meta(OrderMeta::PAYMENT_ID) ? $payment : null;
    }

    /**
     * Retrieves one of the order's payments (current or earlier) and applies it: for webhooks, which carry a
     * snapshot, never the latest state. A payment that isn't the order's changes nothing.
     *
     * @throws RoutableException     The API didn't answer (the webhook is retried).
     * @throws NotConnectedException No saved connection.
     * @throws OrderBusyException    An approval was left undone (the webhook is retried).
     */
    public function sync(Order $order, string $paymentId): Outcome
    {
        $this->leftAlone = '';
        if (!self::belongs($order, $paymentId)) {
            $this->leftAlone = 'not_this_order';

            return Outcome::Pending;
        }
        $this->deferred = false;

        return $this->settled($this->apply($order, $this->retrieve($order, $paymentId)));
    }

    /**
     * Why the last {@see self::sync()} or {@see self::adopt()} left the event alone; '' when it applied it.
     */
    public function leftAlone(): string
    {
        return $this->leftAlone;
    }

    /**
     * What the order's saved state says, without a call.
     */
    public function savedOutcome(Order $order): Outcome
    {
        if (self::isPaid($order)) {
            return Outcome::Approved;
        }
        $status = $order->meta(OrderMeta::PAYMENT_STATUS);
        if ('' === $status) {
            return Outcome::Pending;
        }
        $known = PaymentStatus::fromApi($status);

        return self::declinedInline($order, $known) ? Outcome::Failed : self::outcomeOfStatus($known);
    }

    /**
     * Whether the order counts as paid: a payment of its own paid it ({@see OrderMeta::PAID_BY}).
     */
    public static function isPaid(Order $order): bool
    {
        return '' !== $order->meta(OrderMeta::PAID_BY);
    }

    /**
     * Whether the order was marked failed for its current payment.
     */
    public static function isFailed(Order $order): bool
    {
        return 'yes' === $order->meta(OrderMeta::FAILED);
    }

    /**
     * Whether the order's current payment waits for a card: its first, or another after a decline.
     */
    public static function awaitsCard(Order $order): bool
    {
        $status = $order->meta(OrderMeta::PAYMENT_STATUS);

        return PaymentStatus::RequiresPaymentMethod->value === $status || PaymentStatus::Declined->value === $status;
    }

    /**
     * A payment's outcome on its order: a card fields decline fails here (the shopper is on the store's page); on
     * the payment page they're still there to try another card, so it waits.
     */
    public static function outcomeOn(Order $order, Payment $payment): Outcome
    {
        return self::declinedInline($order, $payment->status) ? Outcome::Failed : self::outcomeOf($payment);
    }

    /**
     * The outcome a payment's status maps to.
     */
    public static function outcomeOf(Payment $payment): Outcome
    {
        return self::outcomeOfStatus($payment->status);
    }

    /**
     * Why a payment didn't go through, for the shopper: the decline's own message (written for shoppers), else a
     * short general one. Plain text, at most 255 characters.
     */
    public static function messageOf(Payment $payment): string
    {
        $message = match ($payment->status) {
            PaymentStatus::Expired => Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_EXPIRED', 'Your payment session expired. Please try again.'),
            PaymentStatus::Canceled => Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_CANCELED', 'Your payment was cancelled. Please try again.'),
            default => trim(strip_tags((string) ($payment->decline->message ?? $payment->failureMessage ?? ''))),
        };

        return mb_substr('' === $message ? self::declinedMessage() : $message, 0, self::MAX_MESSAGE);
    }

    /**
     * The general decline message.
     */
    public static function declinedMessage(): string
    {
        return Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_DECLINED', 'Your card was declined. Please try another card.');
    }

    /**
     * Whether a payment is the order's, current or earlier.
     */
    public static function belongs(Order $order, string $paymentId): bool
    {
        if ('' === $paymentId) {
            return false;
        }

        return $order->meta(OrderMeta::PAYMENT_ID) === $paymentId || in_array($paymentId, self::canceled($order), true);
    }

    /**
     * The order's earlier payments.
     *
     * @return list<string>
     */
    public static function canceled(Order $order): array
    {
        $list = $order->meta(OrderMeta::CANCELED_PAYMENTS);

        return '' === $list ? [] : array_values(array_filter(explode(',', $list)));
    }

    /**
     * Adds a payment to the order's earlier ones (saved with the order).
     */
    public static function listEarlier(Order $order, string $paymentId): void
    {
        $earlier = self::canceled($order);
        if (!in_array($paymentId, $earlier, true)) {
            $earlier[] = $paymentId;
            $order->setMeta(OrderMeta::CANCELED_PAYMENTS, implode(',', array_slice($earlier, -self::EARLIER_KEPT)));
        }
    }

    /**
     * @throws OrderBusyException An approval was left undone.
     */
    private function settled(Outcome $outcome): Outcome
    {
        if ($this->deferred) {
            $this->deferred = false;

            throw new OrderBusyException();
        }

        return $outcome;
    }

    /**
     * Lets go of the order's current payment that succeeded for another total or currency.
     */
    private function letGo(Order $order, Payment $payment): Outcome
    {
        self::listEarlier($order, $payment->id);
        $order->deleteMeta(OrderMeta::PAYMENT_ID);
        $order->deleteMeta(OrderMeta::PAYMENT_STATUS);
        $this->noteOtherTotal($order, $payment);

        return Outcome::Pending;
    }

    private function noteOtherTotal(Order $order, Payment $payment): void
    {
        try {
            $total = Money::fromMinor($order->totalMinor(), $order->currency()) . ' ' . $order->currency();
        } catch (\InvalidArgumentException) {
            $total = '?';
        }
        $this->noteRefund($order, $payment, sprintf(
            "Routable payment %1\$s of %2\$s succeeded, but this order's total is %3\$s, so it was not marked paid. Refund %1\$s in your Routable dashboard.",
            $payment->id,
            Money::fromMinor($payment->amount, $payment->currency) . ' ' . strtoupper($payment->currency),
            $total
        ));
        $this->logger->warning("A payment succeeded for another total than the order's; the order is unpaid.", self::context($order, $payment));
    }

    /**
     * Notes a payment to refund, once per payment, and saves the order.
     */
    private function noteRefund(Order $order, Payment $payment, string $note): void
    {
        $list = $order->meta(OrderMeta::REFUND_NOTED);
        $noted = '' === $list ? [] : explode(',', $list);
        $new = !in_array($payment->id, $noted, true);
        if ($new) {
            $noted[] = $payment->id;
            $order->setMeta(OrderMeta::REFUND_NOTED, implode(',', array_slice($noted, -self::EARLIER_KEPT)));
        }
        $order->save();
        if ($new) {
            $order->note($note);
        }
    }

    /**
     * Marks the order paid or failed under the status lock, after reading it again, and only while the payment is
     * still the stored order's current one.
     */
    private function transition(Order $order, Payment $payment, Outcome $outcome): void
    {
        $orderId = $order->id();
        if (!$this->locks->acquire($orderId, self::STATUS_LOCK_TTL, OrderLock::STATUS)) {
            $this->deferred = $this->deferred || Outcome::Approved === $outcome;
            $this->logger->info('Order status left to the request already applying it.', self::context($order, $payment));

            return;
        }

        try {
            $latest = $this->orders->find($orderId) ?? $order;
            if (self::isPaid($latest)) {
                return;
            }
            if ($latest->meta(OrderMeta::PAYMENT_ID) !== $payment->id || (Outcome::Approved === $outcome && !self::pays($latest, $payment))) {
                $this->deferred = $this->deferred || Outcome::Approved === $outcome;
                $this->logger->info('Order status left: the order changed meanwhile.', self::context($order, $payment));

                return;
            }
            if (Outcome::Approved === $outcome) {
                foreach ([$order, $latest] as $copy) {
                    $copy->setMeta(OrderMeta::PAID_BY, $payment->id);
                    $copy->deleteMeta(OrderMeta::FAILED);
                }
                $latest->save();
                $order->save();
                $latest->changeStatus($this->settings->statusId(Settings::PAID_STATUS_ID), sprintf('Routable payment %s approved.', $payment->id));
                $this->logger->info('Order paid.', self::context($order, $payment));
            } elseif (!self::isFailed($latest)) {
                foreach ([$order, $latest] as $copy) {
                    $copy->setMeta(OrderMeta::FAILED, 'yes');
                }
                $latest->save();
                $order->save();
                $latest->changeStatus($this->settings->statusId(Settings::FAILED_STATUS_ID), sprintf('Routable payment %1$s failed: %2$s', $payment->id, self::messageOf($payment)));
                $this->logger->info('Order failed.', self::context($order, $payment));
            }
        } finally {
            $this->locks->release($orderId, OrderLock::STATUS);
        }
    }

    /**
     * GET a payment, its log lines naming the order and payment.
     *
     * @throws RoutableException
     * @throws NotConnectedException
     */
    private function retrieve(Order $order, string $paymentId): Payment
    {
        return LogContext::with(
            ['order_id' => $order->id(), 'payment_id' => $paymentId],
            fn (): Payment => $this->clients->client()->payments->retrieve($paymentId)
        );
    }

    private static function declinedInline(Order $order, PaymentStatus $status): bool
    {
        return PaymentStatus::Declined === $status && 'inline' === $order->meta(OrderMeta::INTEGRATION);
    }

    /**
     * An earlier payment of the order (see the class description).
     */
    private function applyEarlier(Order $order, Payment $payment, Outcome $outcome): Outcome
    {
        $earlier = in_array($payment->id, self::canceled($order), true);
        if ($earlier && self::partlyPaid($payment)) {
            $this->keepPartly($order, $payment);

            return $outcome;
        }
        if (Outcome::Approved !== $outcome || !$earlier) {
            $this->leftAlone = Outcome::Approved === $outcome ? 'not_this_order' : 'not_succeeded';

            return $outcome;
        }
        if (self::isPaid($order)) {
            $this->noteRefund($order, $payment, sprintf(
                'Routable payment %1$s also succeeded, but this order is paid by %2$s. Refund %1$s in your Routable dashboard.',
                $payment->id,
                $order->meta(OrderMeta::PAID_BY)
            ));
            $this->logger->warning('A second payment succeeded on a paid order.', self::context($order, $payment));

            return $outcome;
        }
        if (!self::pays($order, $payment)) {
            $order->save();
            $this->noteOtherTotal($order, $payment);

            return Outcome::Pending;
        }

        // The earlier payment takes over: the one it replaces stays listed (and is closed while it's still open).
        $previous = $order->meta(OrderMeta::PAYMENT_ID);
        if ('' !== $previous && $previous !== $payment->id) {
            if (self::awaitsCard($order)) {
                $this->cancel($order, $previous);
            }
            self::listEarlier($order, $previous);
        }
        $order->setMeta(OrderMeta::PAYMENT_ID, $payment->id);
        $order->deleteMeta(OrderMeta::FAILED);
        $order->save();

        return $this->apply($order, $payment);
    }

    private function cancel(Order $order, string $paymentId): void
    {
        try {
            LogContext::with(['order_id' => $order->id(), 'payment_id' => $paymentId], fn () => $this->clients->client()->payments->cancel($paymentId));
        } catch (NotConnectedException) {
            $this->logger->warning('Replaced payment not cancelled: no saved connection.', ['order_id' => $order->id()]);
        } catch (RoutableException $e) {
            $this->logger->info('Replaced payment not cancelled.', self::errorContext($order, $paymentId, $e));
        }
    }

    private static function outcomeOfStatus(PaymentStatus $status): Outcome
    {
        return match ($status) {
            PaymentStatus::Succeeded, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded => Outcome::Approved,
            PaymentStatus::Failed, PaymentStatus::Canceled, PaymentStatus::Expired => Outcome::Failed,
            PaymentStatus::RequiresAction => Outcome::Action,
            default => Outcome::Pending,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function context(Order $order, Payment $payment): array
    {
        return ['order_id' => $order->id(), 'payment_id' => $payment->id, 'status' => $payment->status->value];
    }

    /**
     * @return array<string, mixed>
     */
    private static function errorContext(Order $order, string $paymentId, RoutableException $e): array
    {
        $context = ['order_id' => $order->id(), 'payment_id' => $paymentId];
        if ($e instanceof ApiException) {
            $context['http_status'] = $e->httpStatus;
            $context['code'] = (string) $e->errorCode;
            $context['request_id'] = (string) $e->requestId;
        } else {
            $context['error'] = get_class($e);
        }

        return $context;
    }
}
