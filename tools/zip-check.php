<?php

/**
 * The zip's gate in CI: php tools/zip-check.php <zip>. See {@see \Routable\ZenCart\Tools\ZipCheck::run()}.
 */

declare(strict_types=1);

require __DIR__ . '/ReleaseCheck.php';
require __DIR__ . '/ZipCheck.php';

$args = array_values(array_map('strval', array_slice((array) ($_SERVER['argv'] ?? []), 1)));

exit(\Routable\ZenCart\Tools\ZipCheck::run($args, STDOUT, STDERR));
