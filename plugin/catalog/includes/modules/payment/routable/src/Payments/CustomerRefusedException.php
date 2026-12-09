<?php

/**
 * The API refused the payment because of its customer.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

use Routable\ZenCart\Vendor\Routable\Exception\RoutableException;

/**
 * The payment is sent again with another customer ({@see Customers::next()}).
 */
final class CustomerRefusedException extends \RuntimeException
{
    public function __construct(public readonly RoutableException $refusal)
    {
        parent::__construct('The customer was refused.');
    }
}
