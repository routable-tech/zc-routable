<?php

/**
 * What a payment's status means for its order.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

/**
 * Returned by {@see StatusSync} and sent to the confirming page by the status check (as the value).
 */
enum Outcome: string
{
    /** `succeeded` (or refunded since): the order is paid. */
    case Approved = 'approved';

    /** `failed`, `canceled`, `expired`, or a card fields decline: the customer pays again. */
    case Failed = 'failed';

    /** `requires_action`: the customer must go to `next_action.url` (3-D Secure). */
    case Action = 'action';

    /** `requires_payment_method`, `processing`, `requires_capture`, or not known yet: keep waiting. */
    case Pending = 'pending';
}
