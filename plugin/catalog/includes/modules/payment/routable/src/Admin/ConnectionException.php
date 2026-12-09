<?php

/**
 * A connection that could not be made or checked.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Admin;

/**
 * Its message is plain translated text for the admin; `field` names the form field at fault, if one is.
 */
final class ConnectionException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $field = '', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
