<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Fakes;

use Routable\ZenCart\Db\Database;
use Routable\ZenCart\Db\Schema;

/**
 * The plugin's database on SQLite in memory: the parts of Zen Cart's tables the plugin reads and writes, and the
 * plugin's own tables made from {@see Schema}, as the installer makes them. zen_update_orders_history() (stubbed)
 * writes its history row and status here, as Zen Cart's does.
 */
final class SqliteDatabase implements Database
{
    public readonly \PDO $pdo;

    public function __construct()
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $this->pdo->exec(
            'CREATE TABLE orders (orders_id INTEGER PRIMARY KEY AUTOINCREMENT, customers_id INT NOT NULL DEFAULT 0, customers_name VARCHAR(255) NOT NULL DEFAULT \'\','
            . ' customers_email_address VARCHAR(96) NOT NULL DEFAULT \'\', customers_telephone VARCHAR(32) NOT NULL DEFAULT \'\','
            . ' billing_name VARCHAR(255) NOT NULL DEFAULT \'\', billing_street_address VARCHAR(255) NOT NULL DEFAULT \'\','
            . ' billing_suburb VARCHAR(255) NOT NULL DEFAULT \'\', billing_city VARCHAR(255) NOT NULL DEFAULT \'\','
            . ' billing_postcode VARCHAR(255) NOT NULL DEFAULT \'\', billing_state VARCHAR(255) NOT NULL DEFAULT \'\','
            . ' billing_country VARCHAR(255) NOT NULL DEFAULT \'\', payment_method VARCHAR(255) NOT NULL DEFAULT \'\','
            . ' payment_module_code VARCHAR(32) NOT NULL DEFAULT \'\', currency CHAR(3) NOT NULL DEFAULT \'EUR\','
            . ' currency_value DECIMAL(14,6) NOT NULL DEFAULT 1, order_total DECIMAL(15,4) NOT NULL DEFAULT 0,'
            . ' orders_status INT NOT NULL DEFAULT 1, last_modified DATETIME NULL)'
        );
        $this->pdo->exec(
            'CREATE TABLE orders_status_history (orders_status_history_id INTEGER PRIMARY KEY AUTOINCREMENT, orders_id INT NOT NULL,'
            . ' orders_status_id INT NOT NULL, customer_notified INT NOT NULL DEFAULT 0, comments TEXT, updated_by VARCHAR(45) NOT NULL DEFAULT \'\')'
        );
        $this->pdo->exec(
            'CREATE TABLE configuration (configuration_id INTEGER PRIMARY KEY AUTOINCREMENT, configuration_title TEXT NOT NULL DEFAULT \'\','
            . ' configuration_key VARCHAR(180) NOT NULL UNIQUE, configuration_value TEXT NOT NULL, configuration_description TEXT NOT NULL DEFAULT \'\','
            . ' configuration_group_id INT NOT NULL DEFAULT 0, sort_order INT NULL, date_added DATETIME NULL, last_modified DATETIME NULL,'
            . ' use_function TEXT NULL, set_function TEXT NULL)'
        );
        $this->pdo->exec('CREATE TABLE countries (countries_id INTEGER PRIMARY KEY AUTOINCREMENT, countries_name VARCHAR(64) NOT NULL, countries_iso_code_2 CHAR(2) NOT NULL)');
        $this->pdo->exec(
            'CREATE TABLE orders_status (orders_status_id INT NOT NULL, language_id INT NOT NULL DEFAULT 1, orders_status_name VARCHAR(32) NOT NULL,'
            . ' sort_order INT NOT NULL DEFAULT 0, PRIMARY KEY (orders_status_id, language_id))'
        );
        $this->pdo->exec('CREATE TABLE languages (languages_id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(32) NOT NULL, code CHAR(5) NOT NULL)');
        $this->pdo->exec("INSERT INTO languages (name, code) VALUES ('English', 'en')");
        foreach (Schema::tables('sqlite') as $sql) {
            $this->pdo->exec($sql);
        }
        $this->pdo->exec("INSERT INTO countries (countries_name, countries_iso_code_2) VALUES ('Germany', 'DE'), ('United Kingdom', 'GB')");

        $GLOBALS['zc_history_hook'] = function (int $orderId, string $message, int $status, int $notify): int {
            $current = (int) $this->value('SELECT orders_status FROM orders WHERE orders_id = ?', [$orderId]);
            $new = $status > 0 ? $status : $current;
            $this->execute(
                'INSERT INTO orders_status_history (orders_id, orders_status_id, customer_notified, comments, updated_by) VALUES (?, ?, ?, ?, ?)',
                [$orderId, $new, $notify, $message, 'Routable']
            );
            if ($status > 0) {
                $this->execute('UPDATE orders SET orders_status = ? WHERE orders_id = ?', [$status, $orderId]);
            }

            return (int) $this->lastInsertId();
        };
    }

    public function select(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $rows = [];
        foreach ($statement->fetchAll() as $row) {
            $rows[] = array_map(static fn ($value): ?string => null === $value ? null : (string) $value, $row);
        }

        return $rows;
    }

    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->rowCount();
    }

    public function insertIgnore(string $table, array $row): bool
    {
        $columns = array_keys($row);
        $sql = 'INSERT OR IGNORE INTO ' . $this->table($table) . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')';

        return 1 === $this->execute($sql, array_values($row));
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    public function table(string $name): string
    {
        return $name;
    }

    /**
     * One value.
     *
     * @param list<scalar|null> $params
     */
    public function value(string $sql, array $params = []): ?string
    {
        $rows = $this->select($sql, $params);
        $first = $rows[0] ?? [];

        return [] === $first ? null : array_values($first)[0];
    }

    /**
     * Adds an order.
     *
     * @param array<string, scalar> $fields Columns over the defaults.
     */
    public function addOrder(array $fields = []): int
    {
        $fields += [
            'customers_id' => 5,
            'customers_name' => 'Ada Lovelace',
            'customers_email_address' => 'ada@example.com',
            'customers_telephone' => '+44 20 7946 0000',
            'billing_name' => 'Ada Lovelace',
            'billing_street_address' => '1 Main St',
            'billing_city' => 'Berlin',
            'billing_postcode' => '10115',
            'billing_country' => 'Germany',
            'payment_method' => 'Online Card Payment',
            'payment_module_code' => 'routable',
            'currency' => 'EUR',
            'currency_value' => 1,
            'order_total' => '19.99',
            'orders_status' => 1,
        ];
        $this->execute(
            'INSERT INTO orders (' . implode(', ', array_keys($fields)) . ') VALUES (' . implode(', ', array_fill(0, count($fields), '?')) . ')',
            array_values($fields)
        );

        return $this->lastInsertId();
    }

    /**
     * An order's history rows.
     *
     * @return list<array<string, string|null>>
     */
    public function history(int $orderId): array
    {
        return $this->select('SELECT orders_status_id, customer_notified, comments FROM orders_status_history WHERE orders_id = ? ORDER BY orders_status_history_id', [$orderId]);
    }
}
