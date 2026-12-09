<?php

/**
 * The plugin's own tables.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Db;

/**
 * Made by the plugin's installer and kept when it's uninstalled (they're the orders' payment records):
 * - `routable_order_meta`: what the plugin keeps per order ({@see \Routable\ZenCart\Payments\OrderMeta});
 * - `routable_payments`: every payment made for an order, current and earlier, to find an order by payment;
 * - `routable_locks`: per-order locks ({@see \Routable\ZenCart\Payments\OrderLock});
 * - `routable_refunds`: refunds asked for in the admin or made in the dashboard, one row each;
 * - `routable_customers`: shoppers' customer IDs per account and mode.
 */
final class Schema
{
    public const ORDER_META = 'routable_order_meta';
    public const PAYMENTS = 'routable_payments';
    public const LOCKS = 'routable_locks';
    public const REFUNDS = 'routable_refunds';
    public const CUSTOMERS = 'routable_customers';

    private const COLUMNS = [
        self::ORDER_META => 'orders_id INT NOT NULL, meta_key VARCHAR(64) NOT NULL, meta_value TEXT NOT NULL, PRIMARY KEY (orders_id, meta_key)',
        self::PAYMENTS => 'payment_id VARCHAR(64) NOT NULL, orders_id INT NOT NULL, PRIMARY KEY (payment_id)',
        self::LOCKS => 'lock_name VARCHAR(64) NOT NULL, expires_at INT NOT NULL, PRIMARY KEY (lock_name)',
        self::REFUNDS => '{ID}, orders_id INT NOT NULL, refund_id VARCHAR(64) NULL, amount INT NOT NULL, currency CHAR(3) NOT NULL,'
            . ' status VARCHAR(32) NOT NULL, reason TEXT NOT NULL, created_at INT NOT NULL',
        self::CUSTOMERS => 'customers_id INT NOT NULL, account_key VARCHAR(80) NOT NULL, customer_ref VARCHAR(64) NOT NULL, PRIMARY KEY (customers_id, account_key)',
    ];

    private function __construct()
    {
    }

    /**
     * Each table's CREATE statement.
     *
     * @param 'mysql'|'sqlite' $dialect
     * @return array<string, string> Table → SQL.
     */
    public static function tables(string $dialect = 'mysql', string $prefix = ''): array
    {
        $id = 'mysql' === $dialect ? 'refund_row INT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'refund_row INTEGER PRIMARY KEY AUTOINCREMENT';
        $tail = 'mysql' === $dialect ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $tables = [];
        foreach (self::COLUMNS as $table => $columns) {
            $tables[$table] = 'CREATE TABLE IF NOT EXISTS ' . $prefix . $table . ' (' . str_replace('{ID}', $id, $columns) . ')' . $tail;
        }

        return $tables;
    }
}
