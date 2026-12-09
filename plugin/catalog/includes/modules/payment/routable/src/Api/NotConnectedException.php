<?php

/**
 * No usable saved connection.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Api;

/**
 * No account is connected, or the saved connection can't make a client.
 */
final class NotConnectedException extends \RuntimeException
{
}
