<?php

/**
 * Acts on verified webhook events.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Webhooks;

use Routable\ZenCart\Api\NotConnectedException;
use Routable\ZenCart\Orders\Order;
use Routable\ZenCart\Orders\Orders;
use Routable\ZenCart\Payments\OrderBusyException;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\PaymentProcessor;
use Routable\ZenCart\Payments\Refunds;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Support\LogContext;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Support\Money;
use Routable\ZenCart\Vendor\Routable\Exception\RoutableException;
use Routable\ZenCart\Vendor\Routable\Log\LogSanitizer;
use Routable\ZenCart\Vendor\Routable\Resource\Event;

/**
 * An event whose metadata lacks `zc_order_id` or `zc_site` isn't this plugin's, and one whose `zc_site` isn't this
 * store is another store's on the same account: both are skipped with no look-up and no log ({@see self::skips()}).
 * The exceptions are a refund made elsewhere and a dispute, which carry no metadata of ours: they're found by their
 * payment ({@see Orders::byPayment()}), and still skipped silently when no order here has it.
 *
 * Only a payment that's the order's own (current or earlier, {@see StatusSync::belongs()}) on an order placed with this
 * module counts: metadata alone is never trusted. A payment the order never tracked (its create answer was lost) whose
 * metadata names this order of this store goes to {@see StatusSync::adopt()}, which checks the payment it retrieves.
 *
 * Event IDs already handled ({@see OrderMeta::HANDLED_EVENTS}, the last 50) are dropped. The event's object is a
 * snapshot and events come in any order, so the latest state is fetched: `payment.*` → {@see StatusSync::sync()};
 * `refund.*` → {@see Refunds::sync()}; `dispute.*` notes the order and changes nothing else; other types are ignored.
 * An event whose change throws (no answer from the API, {@see OrderBusyException}) isn't marked handled, so its
 * redelivery runs it again.
 */
final class EventHandler
{
    private const HANDLED_KEPT = 50;

    private const DISPUTE_NOTES = [
        'dispute.opened' => "A dispute was opened on this payment. Respond in your acquirer's dashboard.",
        'dispute.won' => 'The dispute on this payment was won.',
        'dispute.lost' => 'The dispute on this payment was lost.',
    ];

    public function __construct(
        private readonly StatusSync $status,
        private readonly Refunds $refunds,
        private readonly Logger $logger,
        private readonly Orders $orders,
        private readonly string $site,
    ) {
    }

    /**
     * Whether an event isn't for this store, so nothing is done or logged for it.
     */
    public function skips(Event $event): bool
    {
        $object = $event->dataObject;
        // No object (an event over 30 days old read from the API; webhooks always carry it): nothing names an order.
        if (null === $object) {
            return true;
        }
        if (self::namesAnOrder($object)) {
            return $this->ofAnotherSite($object);
        }
        if (!in_array(self::kind($event), ['refund', 'dispute'], true)) {
            return true;
        }

        return null === $this->orderByPayment(is_string($object['payment_id'] ?? null) ? $object['payment_id'] : '');
    }

    /**
     * Handles one verified event.
     *
     * @throws RoutableException     The API didn't answer: not marked handled, so a retry runs it again.
     * @throws NotConnectedException No saved connection.
     * @throws OrderBusyException    An approval was left undone: not marked handled, so a retry runs it again.
     */
    public function handle(Event $event): void
    {
        $object = $event->dataObject;
        if (null === $object || $this->skips($event)) {
            return;
        }
        $id = is_string($object['id'] ?? null) ? $object['id'] : '';
        $kind = self::kind($event);
        if ('' === $id || !in_array($kind, ['payment', 'refund', 'dispute'], true)) {
            $this->logger->info('Webhook event ignored.', ['event_id' => $event->id, 'type' => $event->type]);
            $this->logOutcome($event, 'ignored', 'other_type');

            return;
        }

        $paymentId = 'payment' === $kind ? $id : (is_string($object['payment_id'] ?? null) ? $object['payment_id'] : '');
        $order = $this->orderOf($object, $paymentId);
        $untracked = null === $order && 'payment' === $kind ? $this->untrackedOrderOf($object, $paymentId) : null;
        if (null !== $untracked) {
            $this->applyOnce($event, $untracked, function () use ($untracked, $paymentId): string {
                $this->status->adopt($untracked, $paymentId);

                return $this->status->leftAlone();
            });

            return;
        }
        if (null === $order) {
            $orderId = self::namedOrderId($object);
            $this->logger->warning('Webhook event names an order that could not be found.', ($orderId > 0 ? ['order_id' => $orderId] : []) + self::summary($event));
            $this->logOutcome($event, 'ignored', 'no_order');

            return;
        }

        $this->applyOnce($event, $order, function () use ($event, $kind, $order, $paymentId, $id): string {
            return match ($kind) {
                'refund' => $this->refunds->sync($order, $id),
                'dispute' => self::noteDispute($event, $order),
                default => $this->syncPayment($event, $order, $paymentId),
            };
        });
    }

    /**
     * An event as the log may show it: its ID, type, payment and refund, each only if it looks harmless.
     *
     * @return array<string, string>
     */
    public static function summary(Event $event): array
    {
        $object = $event->dataObject;
        $id = is_string($object['id'] ?? null) ? $object['id'] : null;
        $kind = self::kind($event);
        $fields = [
            'event_id' => $event->id,
            'type' => $event->type,
            'payment_id' => 'payment' === $kind ? $id : (is_string($object['payment_id'] ?? null) ? $object['payment_id'] : null),
            'refund_id' => 'refund' === $kind ? $id : null,
        ];

        return array_map(
            static fn (string $value): string => (string) LogSanitizer::text($value),
            array_filter($fields, static fn (?string $value): bool => null !== $value && '' !== $value)
        );
    }

    private function syncPayment(Event $event, Order $order, string $paymentId): string
    {
        $this->status->sync($order, $paymentId);
        if ('payment.late_payment' === $event->type) {
            return self::noteLatePayment($event, $order, $paymentId);
        }

        return $this->status->leftAlone();
    }

    /**
     * Notes money that reached a payment after it was closed (the shopper never sees it): it's not part of the payment,
     * so the order stays as it is and the merchant decides. Sent once per attempt.
     */
    private static function noteLatePayment(Event $event, Order $order, string $paymentId): string
    {
        $object = $event->dataObject ?? [];
        $last = null;
        foreach (is_array($object['attempts'] ?? null) ? $object['attempts'] : [] as $attempt) {
            $late = is_array($attempt) && is_array($attempt['late_payment'] ?? null) ? $attempt['late_payment'] : null;
            if (null !== $late && (null === $last || (string) ($late['received_at'] ?? '') >= (string) ($last['received_at'] ?? ''))) {
                $last = $late;
            }
        }
        $amount = $last['amount_received'] ?? null;
        $currency = is_string($object['currency'] ?? null) ? $object['currency'] : '';
        $order->note(sprintf(
            'Routable payment %1$s received %2$s after it was closed. This order is unchanged: ship it or refund the money with your payment provider.',
            $paymentId,
            is_int($amount) && '' !== $currency ? Money::fromMinor($amount, $currency) . ' ' . $currency : 'money',
        ));

        return '';
    }

    /**
     * Notes a dispute's stage on its order. The status stays: the merchant answers in the acquirer's dashboard.
     */
    private static function noteDispute(Event $event, Order $order): string
    {
        if (!isset(self::DISPUTE_NOTES[$event->type])) {
            return 'other_type';
        }
        $order->note(self::DISPUTE_NOTES[$event->type]);

        return '';
    }

    /**
     * Runs an event's change once per order: dropped when its ID was handled already, marked handled after, also when
     * the change left it alone (the log says so).
     *
     * @param callable(): string $change Answers why it left the event alone, '' when it was applied.
     */
    private function applyOnce(Event $event, Order $order, callable $change): void
    {
        $handled = self::handled($order);
        $ids = ['order_id' => $order->id()];
        if (in_array($event->id, $handled, true)) {
            $this->logOutcome($event, 'ignored', 'duplicate', $ids);

            return;
        }

        $reason = LogContext::with($ids, $change);

        // The change may have saved the order through another copy: mark it on the order as stored now.
        $latest = $this->orders->find($order->id()) ?? $order;
        $handled = self::handled($latest);
        $handled[] = $event->id;
        $latest->setMeta(OrderMeta::HANDLED_EVENTS, implode(',', array_slice(array_values(array_unique($handled)), -self::HANDLED_KEPT)));
        $latest->save();
        $outcome = '' === $reason ? 'applied' : 'ignored';
        $this->logger->info('Webhook event ' . $outcome . '.', ['event_id' => $event->id, 'type' => $event->type, 'order_id' => $order->id()]);
        $this->logOutcome($event, $outcome, $reason, $ids);
    }

    /**
     * The delivery's last line in the webhook log.
     *
     * @param array<string, mixed> $ids
     */
    private function logOutcome(Event $event, string $outcome, string $reason, array $ids = []): void
    {
        $fields = ['event' => 'webhook_outcome', 'outcome' => $outcome];
        if ('' !== $reason) {
            $fields['reason'] = $reason;
        }
        $this->logger->webhook('Webhook event ' . $outcome . '.', $fields + $ids + self::summary($event));
    }

    /**
     * The order of a payment: the one the metadata names, else (refunds and disputes) the one that has it.
     *
     * @param array<mixed> $data
     */
    private function orderOf(array $data, string $paymentId): ?Order
    {
        if ('' === $paymentId) {
            return null;
        }
        if (!self::namesAnOrder($data)) {
            return $this->orderByPayment($paymentId);
        }
        $orderId = self::namedOrderId($data);
        $found = $orderId > 0 ? $this->orders->find($orderId) : null;

        return null !== $found && self::paidWith($found, $paymentId) ? $found : null;
    }

    private function orderByPayment(string $paymentId): ?Order
    {
        $found = $this->orders->byPayment($paymentId);

        return null !== $found && self::paidWith($found, $paymentId) ? $found : null;
    }

    /**
     * Whether the order was placed with this module and the payment is its own.
     */
    private static function paidWith(Order $order, string $paymentId): bool
    {
        return PaymentProcessor::MODULE === $order->paymentModule() && StatusSync::belongs($order, $paymentId);
    }

    /**
     * The order of a payment it never tracked: the snapshot says it was made for this order of this store.
     * {@see StatusSync::adopt()} checks that again on the payment it retrieves before anything changes.
     *
     * @param array<mixed> $data
     */
    private function untrackedOrderOf(array $data, string $paymentId): ?Order
    {
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $orderId = self::namedOrderId($data);
        if ('' === $paymentId || $orderId < 1) {
            return null;
        }
        $order = $this->orders->find($orderId);
        if (null === $order || PaymentProcessor::MODULE !== $order->paymentModule() || !$this->status->madeFor($order, $metadata)) {
            return null;
        }

        return $order;
    }

    /**
     * @param array<mixed> $data
     */
    private static function namesAnOrder(array $data): bool
    {
        $metadata = $data['metadata'] ?? null;

        return is_array($metadata) && array_key_exists('zc_order_id', $metadata) && array_key_exists('zc_site', $metadata);
    }

    /**
     * @param array<mixed> $data An object naming an order.
     */
    private function ofAnotherSite(array $data): bool
    {
        return !is_array($data['metadata'] ?? null) || $this->site !== $data['metadata']['zc_site'];
    }

    /**
     * @param array<mixed> $data
     */
    private static function namedOrderId(array $data): int
    {
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];

        return is_string($metadata['zc_order_id'] ?? null) && ctype_digit($metadata['zc_order_id']) ? (int) $metadata['zc_order_id'] : 0;
    }

    private static function kind(Event $event): string
    {
        return (string) strstr($event->type . '.', '.', true);
    }

    /**
     * @return list<string>
     */
    private static function handled(Order $order): array
    {
        $list = $order->meta(OrderMeta::HANDLED_EVENTS);

        return '' === $list ? [] : array_values(array_filter(explode(',', $list)));
    }
}
