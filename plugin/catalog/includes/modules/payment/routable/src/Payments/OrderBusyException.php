<?php

/**
 * Another request is changing the order.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

/**
 * An approval was left undone; the webhook is answered 409 and delivered again.
 */
final class OrderBusyException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The order is being updated by another request.');
    }
}
