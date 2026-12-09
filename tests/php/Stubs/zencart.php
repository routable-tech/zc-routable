<?php

/**
 * Zen Cart's functions the plugin calls, stubbed for the tests. Each records its calls in $GLOBALS['zc_calls'].
 */

declare(strict_types=1);

if (!defined('IS_ADMIN_FLAG')) {
    define('IS_ADMIN_FLAG', false);
}
if (!defined('DB_PREFIX')) {
    define('DB_PREFIX', '');
}

$GLOBALS['zc_calls'] = [];

if (!function_exists('zen_update_orders_history')) {
    /**
     * Records the call; the tests' database writes the row (see Fakes\SqliteDatabase::history()).
     */
    function zen_update_orders_history($orders_id, $message = '', $updated_by = null, $orders_new_status = -1, $notify_customer = -1): int
    {
        $GLOBALS['zc_calls'][] = ['zen_update_orders_history', (int) $orders_id, (string) $message, $updated_by, (int) $orders_new_status, (int) $notify_customer];
        $hook = $GLOBALS['zc_history_hook'] ?? null;
        if (is_callable($hook)) {
            return (int) $hook((int) $orders_id, (string) $message, (int) $orders_new_status, (int) $notify_customer);
        }
        return 1;
    }
}
