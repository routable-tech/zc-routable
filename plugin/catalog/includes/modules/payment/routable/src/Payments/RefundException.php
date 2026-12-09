<?php

/**
 * A refund that wasn't sent.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

/**
 * Carries a plain-text message for the admin who asked for the refund.
 */
final class RefundException extends \RuntimeException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
