<?php

/**
 * Loads the plugin's classes (and its copy of the PHP SDK) once per request, wherever it starts: the payment module,
 * its observer, its page, its status check, the webhook and the admin.
 */

declare(strict_types=1);

if (!class_exists(\Routable\ZenCart\Autoloader::class, false)) {
    require_once __DIR__ . '/src/Autoloader.php';
    \Routable\ZenCart\Autoloader::plugin(__DIR__)->register();
}
