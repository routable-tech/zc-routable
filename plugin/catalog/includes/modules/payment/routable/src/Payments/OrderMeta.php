<?php

/**
 * What the plugin keeps per order.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

/**
 * Keys of `routable_order_meta`, read and written through {@see \Routable\ZenCart\Orders\Order}.
 */
final class OrderMeta
{
    /** The current payment, `pay_…`. */
    public const PAYMENT_ID = 'payment_id';

    /** The current payment's status as last seen (the API's value). */
    public const PAYMENT_STATUS = 'payment_status';

    /** The Idempotency-Key the current payment was made with. */
    public const IDEMPOTENCY_KEY = 'idempotency_key';

    /** `amount:currency` the current payment was made for; a change starts a new attempt. */
    public const PAYMENT_FINGERPRINT = 'payment_fingerprint';

    /** Payment page attempt number, part of its idempotency key; starts at 1. */
    public const ATTEMPT = 'attempt';

    /** `redirect` or `inline`: how the current payment was taken. */
    public const INTEGRATION = 'integration';

    /** The method the payment page was made for (`payment_method`), or '' for its own choice. */
    public const METHOD = 'method';

    /**
     * Where the shopper pays the payment page's payment: `pay_… https://…`, the payment it's for and its page's link. A
     * shopper back from a payment still open goes there again ({@see PaymentProcessor}). Whoever has the link can pay with
     * it, so it's never logged, and goes once the payment ends.
     */
    public const CHECKOUT_URL = 'checkout_url';

    /** `yes` / `no`: the payment's livemode. */
    public const LIVEMODE = 'livemode';

    /** The payment that paid the order, `pay_…`, set once. The order counts as paid while it's set. */
    public const PAID_BY = 'paid_by';

    /** `yes` once the order was marked failed for its current payment. */
    public const FAILED = 'failed';

    /** Earlier payment IDs (comma separated, the last 20): cancelled ones, and untracked ones a webhook showed. */
    public const CANCELED_PAYMENTS = 'canceled_payments';

    /** Payment IDs (the last 20) already noted for a refund in the dashboard. */
    public const REFUND_NOTED = 'refund_noted';

    /**
     * A card fields payment sent but not answered: JSON `{key, fingerprint, params}`. Saved before the call, cleared
     * once the API answers; while it's set the next attempt replays it first, so a lost answer is never paid twice.
     */
    public const PENDING_REQUEST = 'pending_request';

    /** What the order's payment page payment was made with for `customer`, JSON, or `none`. */
    public const CUSTOMER_SENT = 'customer_sent';

    /** Up to 50 event IDs already applied to this order: webhook dedupe. */
    public const HANDLED_EVENTS = 'handled_events';

    /** The order's secret for its pages (return, pay again, status), 32 hex characters. */
    public const ORDER_KEY = 'order_key';

    /** What the order was made with at checkout, JSON ({@see Snapshot}): items, contact, billing address. */
    public const SNAPSHOT = 'snapshot';

    /** The voucher the current payment waits on, JSON ({@see Voucher}): set while it's waiting, kept for the record. */
    public const VOUCHER = 'voucher';

    /** What a partly paid payment had received and still lacked when it was last noted (`pay_…:received/remaining`). */
    public const PARTLY_PAID = 'partly_paid';

    private function __construct()
    {
    }
}
