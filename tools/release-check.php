<?php

/**
 * The release workflow's gate: php tools/release-check.php <X.Y.Z> <notes file> <tags file>. See
 * {@see \Routable\ZenCart\Tools\ReleaseCheck::run()}.
 */

declare(strict_types=1);

require __DIR__ . '/ReleaseCheck.php';

$args = array_values(array_map('strval', array_slice((array) ($_SERVER['argv'] ?? []), 1)));

exit(\Routable\ZenCart\Tools\ReleaseCheck::run($args, dirname(__DIR__), STDOUT, STDERR));
