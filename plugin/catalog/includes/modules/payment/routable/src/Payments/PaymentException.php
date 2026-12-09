<?php

/**
 * A payment that could not be made, with a message for the shopper.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

/**
 * Its message is plain text for the shopper, translated, and never names Routable.
 */
final class PaymentException extends \RuntimeException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
