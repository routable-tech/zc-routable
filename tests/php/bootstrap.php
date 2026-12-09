<?php

/**
 * The test bootstrap: Composer's autoloader without Strauss's development aliases, and the few Zen Cart functions
 * the plugin calls, stubbed.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Strauss adds a development loader that answers the SDK's unprefixed names (Routable\…) with the prefixed classes.
// The plugin has no such loader, so the tests don't either: a test or class naming the SDK without the prefix fails.
foreach (spl_autoload_functions() as $routableLoader) {
    if (is_array($routableLoader) && $routableLoader[0] instanceof \Routable\ZenCart\Vendor\AliasAutoloader) {
        spl_autoload_unregister($routableLoader);
    }
}
unset($routableLoader);

require __DIR__ . '/Stubs/zencart.php';
