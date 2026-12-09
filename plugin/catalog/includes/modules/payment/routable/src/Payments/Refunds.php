<?php

/**
 * Refunds from the order page, and refunds made elsewhere.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

use Routable\ZenCart\Api\ClientFactory;
use Routable\ZenCart\Api\NotConnectedException;
use Routable\ZenCart\Db\Database;
use Routable\ZenCart\Db\Schema;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\LogContext;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Support\Money;
use Routable\ZenCart\Support\Text;
use Routable\ZenCart\Vendor\Routable\Enum\RefundStatus;
use Routable\ZenCart\Vendor\Routable\Exception\ApiException;
use Routable\ZenCart\Vendor\Routable\Exception\RoutableException;
use Routable\ZenCart\Vendor\Routable\Resource\Refund;

/**
 * Zen Cart keeps no refunds of its own, so each one is a row of `routable_refunds`, written before the call: its row
 * number is in the key (`zc-{install}-{order}-refund-{row}`) and the metadata (`zc_refund_row`). `POST /v1/refunds`
 * is for the payment that paid the order ({@see OrderMeta::PAID_BY}), the amount in minor units (none: the rest), the
 * admin's reason in metadata `zc_reason` (the API's `reason` is an enum, left out).
 *
 * - No answer (timeout, 5xx after the retries): the row stays `sending`, and asking again for the same amount sends it
 *   again under its key, so the API answers the refund it made, never a second one. Another amount is a new row.
 * - Refused: the row is `refused` and never sent again.
 * - Answered: the row gets the `re_…` ID and status; the order a note now, and one per status after
 *   ({@see self::apply()}, from `refund.*` webhooks).
 * - A refund made elsewhere (the dashboard, say) is recorded from its `refund.succeeded` webhook ({@see self::sync()}).
 * Once succeeded refunds add up to the order's total, the order moves to the refunded status when one is set. Stock is
 * left alone. Notes are for the admin only.
 */
final class Refunds
{
    private const MAX_REASON = 500;
    private const RECORD_LOCK_TTL = 30;
    private const SENDING = 'sending';
    private const REFUSED = 'refused';

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly Settings $settings,
        private readonly OrderLock $locks,
        private readonly Database $db,
        private readonly Logger $logger,
        private readonly string $site,
    ) {
    }

    /**
     * Sends a refund of the order's payment.
     *
     * @param string $amount The admin's amount in the order's currency; '' for the rest.
     * @throws RefundException With a message for the admin.
     */
    public function refund(Order $order, string $amount, string $reason): void
    {
        $paymentId = $order->meta(OrderMeta::PAID_BY);
        if ('' === $paymentId) {
            throw new RefundException(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_NOT_PAID', 'This order has no paid payment to refund.'));
        }
        $currency = $order->currency();
        $minor = 0;
        if ('' !== trim($amount)) {
            try {
                $minor = Money::toMinor(trim($amount), $currency);
            } catch (\InvalidArgumentException) {
                $minor = 0;
            }
            if ($minor < 1) {
                throw new RefundException(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_AMOUNT', 'Enter an amount to refund.'));
            }
        }
        $reason = mb_substr(trim(strip_tags($reason)), 0, self::MAX_REASON);
        try {
            $client = $this->clients->client();
        } catch (NotConnectedException) {
            throw new RefundException(Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_CONNECT', 'Connect your Routable account first.'));
        }

        $row = $this->row($order, $minor, $currency, $reason);
        $params = ['payment_id' => $paymentId];
        if ($minor > 0) {
            $params['amount'] = $minor;
        }
        $metadata = ['zc_order_id' => (string) $order->id(), 'zc_site' => $this->site, 'zc_refund_row' => (string) $row];
        if ('' !== $reason) {
            $metadata['zc_reason'] = $reason;
        }
        $params['metadata'] = $metadata;
        $key = Idempotency::refundKey($this->settings->ensureInstallId()->installId(), $order->id(), $row);

        try {
            $refund = LogContext::with(['order_id' => $order->id(), 'payment_id' => $paymentId], fn (): Refund => $client->refunds->create($params, $key));
        } catch (RoutableException $e) {
            throw $this->apiError($order, $row, $e);
        }

        $this->db->execute(
            'UPDATE ' . $this->table() . ' SET refund_id = ?, amount = ? WHERE refund_row = ?',
            [$refund->id, $refund->amount, $row]
        );
        $this->logger->info('Refund requested.', ['order_id' => $order->id(), 'payment_id' => $paymentId, 'refund_id' => $refund->id]);
        $this->apply($order, $refund);
    }

    /**
     * From a verified `refund.*` webhook, or a refund just made: saves its status on its row and notes it on the order
     * once per status. A refund with no row of this order changes nothing here ({@see self::sync()} records those).
     */
    public function apply(Order $order, Refund $refund): void
    {
        $row = $this->rowOf($order, $refund);
        if (null === $row || $refund->status->value === $row['status']) {
            return;
        }
        $this->db->execute('UPDATE ' . $this->table() . ' SET status = ?, amount = ? WHERE refund_row = ?', [$refund->status->value, $refund->amount, $row['refund_row']]);
        $shown = self::shown($refund);
        $note = match ($refund->status) {
            RefundStatus::Pending => sprintf('Routable refund %1$s of %2$s requested.', $refund->id, $shown),
            RefundStatus::Succeeded => sprintf('Routable refund %1$s of %2$s succeeded.', $refund->id, $shown),
            RefundStatus::Failed => sprintf('Routable refund %1$s of %2$s failed (%3$s). The money was not returned.', $refund->id, $shown, $refund->failureCode->value ?? 'unknown'),
            default => '',
        };
        if (RefundStatus::Succeeded === $refund->status && $this->wholeOrderRefunded($order)) {
            $order->changeStatus($this->settings->statusId(Settings::REFUNDED_STATUS_ID), $note);
        } elseif ('' !== $note) {
            $order->note($note);
        }
        if (RefundStatus::Failed === $refund->status) {
            $this->logger->warning('Refund failed.', ['order_id' => $order->id(), 'refund_id' => $refund->id, 'code' => $refund->failureCode->value ?? 'unknown']);
        }
    }

    /**
     * Retrieves a refund and applies it to its order: for webhooks, which carry a snapshot. Only a refund of the
     * payment that paid the order counts; one of an earlier payment (a second payment, refunded) never does.
     *
     * @return string Why it was left alone, for the webhook log; '' when it was applied.
     * @throws RoutableException     The API didn't answer (the webhook is retried).
     * @throws NotConnectedException No saved connection.
     * @throws OrderBusyException    Another request is changing the order (the webhook is retried).
     */
    public function sync(Order $order, string $refundId): string
    {
        $refund = LogContext::with(['order_id' => $order->id(), 'refund_id' => $refundId], fn (): Refund => $this->clients->client()->refunds->retrieve($refundId));
        $paid = $order->meta(OrderMeta::PAID_BY);
        if ('' === $paid || $refund->paymentId !== $paid) {
            $this->logger->warning("Refund ignored: not the payment of this order.", ['order_id' => $order->id(), 'refund_id' => $refund->id]);

            return 'not_this_order';
        }
        if (RefundStatus::Succeeded === $refund->status && null === $this->rowOf($order, $refund)) {
            $this->recordOutside($order, $refund);

            return '';
        }
        $this->apply($order, $refund);

        return '';
    }

    /**
     * What's left to refund as far as this store knows: the order's total less succeeded and pending refunds.
     */
    public function leftToRefund(Order $order): int
    {
        try {
            $total = $order->totalMinor();
        } catch (\InvalidArgumentException) {
            return 0;
        }
        $taken = $this->db->select(
            'SELECT COALESCE(SUM(amount), 0) AS taken FROM ' . $this->table() . ' WHERE orders_id = ? AND status IN (?, ?) AND currency = ?',
            [$order->id(), RefundStatus::Succeeded->value, RefundStatus::Pending->value, $order->currency()]
        );

        return max(0, $total - (int) ($taken[0]['taken'] ?? 0));
    }

    /**
     * The order's refunds, newest first, for the order page.
     *
     * @return list<array{refund_id: string, amount: int, currency: string, status: string, reason: string, created_at: int}>
     */
    public function list(Order $order): array
    {
        $rows = $this->db->select(
            'SELECT refund_id, amount, currency, status, reason, created_at FROM ' . $this->table() . ' WHERE orders_id = ? ORDER BY refund_row DESC',
            [$order->id()]
        );

        return array_map(static fn (array $row): array => [
            'refund_id' => (string) $row['refund_id'],
            'amount' => (int) $row['amount'],
            'currency' => (string) $row['currency'],
            'status' => (string) $row['status'],
            'reason' => (string) $row['reason'],
            'created_at' => (int) $row['created_at'],
        ], $rows);
    }

    /**
     * The row to send: the newest one of the order still `sending` for this amount (its answer was lost), else a new one.
     */
    private function row(Order $order, int $amount, string $currency, string $reason): int
    {
        $rows = $this->db->select(
            'SELECT refund_row FROM ' . $this->table() . ' WHERE orders_id = ? AND refund_id IS NULL AND status = ? AND amount = ? AND currency = ? ORDER BY refund_row DESC',
            [$order->id(), self::SENDING, $amount, $currency]
        );
        if ([] !== $rows) {
            return (int) $rows[0]['refund_row'];
        }
        $this->db->insertIgnore(Schema::REFUNDS, [
            'orders_id' => $order->id(),
            'amount' => $amount,
            'currency' => $currency,
            'status' => self::SENDING,
            'reason' => $reason,
            'created_at' => time(),
        ]);

        return $this->db->lastInsertId();
    }

    /**
     * A refund's row: by its ID, else the row it names in its metadata when that's this order's and has no ID yet
     * (a webhook before the answer was saved; the ID is saved on it now).
     *
     * @return array{refund_row: int, status: string}|null
     */
    private function rowOf(Order $order, Refund $refund): ?array
    {
        $rows = $this->db->select('SELECT refund_row, status FROM ' . $this->table() . ' WHERE orders_id = ? AND refund_id = ?', [$order->id(), $refund->id]);
        if ([] === $rows) {
            $named = $refund->metadata['zc_refund_row'] ?? '';
            if ((string) $order->id() !== ($refund->metadata['zc_order_id'] ?? null) || $this->site !== ($refund->metadata['zc_site'] ?? null) || !is_string($named) || 1 !== preg_match('/^[1-9]\d*$/D', $named)) {
                return null;
            }
            $claimed = $this->db->execute(
                'UPDATE ' . $this->table() . ' SET refund_id = ? WHERE refund_row = ? AND orders_id = ? AND refund_id IS NULL',
                [$refund->id, (int) $named, $order->id()]
            );
            if (1 !== $claimed) {
                return null;
            }
            $rows = $this->db->select('SELECT refund_row, status FROM ' . $this->table() . ' WHERE refund_row = ?', [(int) $named]);
        }

        return ['refund_row' => (int) $rows[0]['refund_row'], 'status' => (string) $rows[0]['status']];
    }

    /**
     * Records a succeeded refund made elsewhere on its order, under the status lock, after looking again.
     *
     * @throws OrderBusyException
     */
    private function recordOutside(Order $order, Refund $refund): void
    {
        $orderId = $order->id();
        if (!$this->locks->acquire($orderId, self::RECORD_LOCK_TTL, OrderLock::STATUS)) {
            throw new OrderBusyException();
        }

        try {
            if (null !== $this->rowOf($order, $refund)) {
                return;
            }
            $ids = ['order_id' => $orderId, 'refund_id' => $refund->id];
            if (strtoupper($refund->currency) !== $order->currency()) {
                $order->note(sprintf('Routable refund %1$s of %2$s was made outside Zen Cart and was not recorded on this order.', $refund->id, self::shown($refund)));
                $this->logger->warning('Refund made outside Zen Cart not recorded.', $ids);

                return;
            }
            $this->db->insertIgnore(Schema::REFUNDS, [
                'orders_id' => $orderId,
                'refund_id' => $refund->id,
                'amount' => $refund->amount,
                'currency' => strtoupper($refund->currency),
                'status' => $refund->status->value,
                'reason' => '',
                'created_at' => time(),
            ]);
            $note = sprintf('Routable refund %1$s of %2$s was made outside Zen Cart.', $refund->id, self::shown($refund));
            if ($this->wholeOrderRefunded($order)) {
                $order->changeStatus($this->settings->statusId(Settings::REFUNDED_STATUS_ID), $note);
            } else {
                $order->note($note);
            }
            $this->logger->info('Refund made outside Zen Cart recorded.', $ids);
        } finally {
            $this->locks->release($orderId, OrderLock::STATUS);
        }
    }

    private function wholeOrderRefunded(Order $order): bool
    {
        try {
            $total = $order->totalMinor();
        } catch (\InvalidArgumentException) {
            return false;
        }
        $refunded = $this->db->select(
            'SELECT COALESCE(SUM(amount), 0) AS refunded FROM ' . $this->table() . ' WHERE orders_id = ? AND status = ? AND currency = ?',
            [$order->id(), RefundStatus::Succeeded->value, $order->currency()]
        );

        return (int) ($refunded[0]['refunded'] ?? 0) >= $total;
    }

    /**
     * Logs an API failure, marks a refused row so it's never sent again, and makes the admin's message.
     */
    private function apiError(Order $order, int $row, RoutableException $e): RefundException
    {
        $code = $e instanceof ApiException ? (string) $e->errorCode : '';
        $context = ['order_id' => $order->id(), 'code' => '' === $code ? get_class($e) : $code];
        if ($e instanceof ApiException) {
            $context['http_status'] = $e->httpStatus;
            $context['request_id'] = (string) $e->requestId;
        }
        $this->logger->error('Refund not sent.', $context);
        if ($e instanceof ApiException && $e->httpStatus >= 400 && $e->httpStatus < 500 && !in_array($e->httpStatus, [401, 409, 429], true)) {
            $this->db->execute('UPDATE ' . $this->table() . ' SET status = ? WHERE refund_row = ?', [self::REFUSED, $row]);
        }

        $nothingLeft = Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_NOTHING_LEFT', 'Nothing is left to refund on this payment.');
        if ('amount_too_large' === $code) {
            $left = $this->leftAtApi($order->meta(OrderMeta::PAID_BY));
            if (null !== $left && $left[0] < 1) {
                return new RefundException($nothingLeft, $e);
            }
            if (null !== $left) {
                return new RefundException(Text::format(
                    'MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_AT_MOST',
                    'No more than %s can be refunded on this payment.',
                    Money::fromMinor($left[0], $left[1]) . ' ' . $left[1]
                ), $e);
            }
        }

        return new RefundException(match ($code) {
            'payment_already_refunded' => $nothingLeft,
            'amount_too_large' => Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_TOO_LARGE', 'This amount is more than is left to refund.'),
            'payment_unexpected_state' => Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_NOT_YET', 'This payment cannot be refunded yet.'),
            default => Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_NOT_SENT', 'The refund could not be sent to Routable. Please try again.'),
        }, $e);
    }

    /**
     * What's left to refund on the payment as the API counts it: captured, less refunded and pending refunds. Null when
     * it can't be read; it only words an error.
     *
     * @return array{int, string}|null Minor units and currency.
     */
    private function leftAtApi(string $paymentId): ?array
    {
        try {
            $client = $this->clients->client();
            $payment = $client->payments->retrieve($paymentId);
            $left = $payment->amountCaptured - $payment->amountRefunded;
            foreach ($client->refunds->list(['payment_id' => $paymentId, 'limit' => 100])->autoPaging() as $refund) {
                if (RefundStatus::Pending === $refund->status) {
                    $left -= $refund->amount;
                }
            }
        } catch (RoutableException | NotConnectedException) {
            return null;
        }

        return [max(0, $left), $payment->currency];
    }

    private static function shown(Refund $refund): string
    {
        return Money::fromMinor($refund->amount, $refund->currency) . ' ' . strtoupper($refund->currency);
    }

    private function table(): string
    {
        return $this->db->table(Schema::REFUNDS);
    }
}
