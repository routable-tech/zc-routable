<?php

/**
 * Zen Cart's database.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Db;

/**
 * Over Zen Cart's `$db` (queryFactory): `?` placeholders are filled in order, strings escaped with its own
 * `prepare_input()` and quoted, numbers and booleans written as numbers, null as NULL. Placeholders are only ever
 * in the plugin's own SQL, never in values, so a `?` inside a value is left alone.
 */
final class ZenDatabase implements Database
{
    /**
     * @param \queryFactory $db Zen Cart's $db (typed object: the tests pass a fake over SQLite).
     * @param string $prefix The store's table prefix, DB_PREFIX.
     */
    public function __construct(private readonly object $db, private readonly string $prefix = '')
    {
    }

    public function select(string $sql, array $params = []): array
    {
        $rows = [];
        // Always fresh: Zen Cart answers a SELECT run again in the same request from memory, so a read after the
        // plugin's own write (the order's key given when it's placed, read again to pay) would see the old rows.
        foreach ($this->db->Execute($this->bind($sql, $params), false, false, 0, true) as $row) {
            if (is_array($row)) {
                $rows[] = array_map(static fn ($value): ?string => null === $value ? null : (string) $value, $row);
            }
        }

        return $rows;
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->db->Execute($this->bind($sql, $params));

        return (int) $this->db->affectedRows();
    }

    public function insertIgnore(string $table, array $row): bool
    {
        $sql = 'INSERT IGNORE INTO ' . $this->table($table) . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')';

        return 1 === $this->execute($sql, array_values($row));
    }

    public function lastInsertId(): int
    {
        return (int) $this->db->insert_ID();
    }

    public function table(string $name): string
    {
        return $this->prefix . $name;
    }

    /**
     * The SQL with its values in.
     *
     * @param list<scalar|null> $params
     * @throws \LogicException The placeholders and values don't match.
     */
    private function bind(string $sql, array $params): string
    {
        $parts = explode('?', $sql);
        if (count($parts) - 1 !== count($params)) {
            throw new \LogicException(sprintf('The query has %d placeholders and %d values.', count($parts) - 1, count($params)));
        }
        $bound = $parts[0];
        foreach (array_values($params) as $i => $value) {
            $bound .= $this->literal($value) . $parts[$i + 1];
        }

        return $bound;
    }

    private function literal(bool|float|int|string|null $value): string
    {
        return match (true) {
            null === $value => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value) ? sprintf('%.10F', $value) : 'NULL',
            default => "'" . $this->db->prepare_input($value) . "'",
        };
    }
}
