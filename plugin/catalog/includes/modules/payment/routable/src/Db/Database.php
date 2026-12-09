<?php

/**
 * The store's database.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Db;

/**
 * Zen Cart's `$db` in the store ({@see ZenDatabase}); SQLite in the tests. Queries take `?` placeholders and their
 * values; table names go through {@see self::table()} for the store's prefix.
 */
interface Database
{
    /**
     * Rows of a query.
     *
     * @param list<scalar|null> $params
     * @return list<array<string, string|null>>
     */
    public function select(string $sql, array $params = []): array;

    /**
     * Runs a statement; answers the rows it changed.
     *
     * @param list<scalar|null> $params
     */
    public function execute(string $sql, array $params = []): int;

    /**
     * Inserts a row unless one with the same key exists: atomic, so only one caller gets true.
     *
     * @param array<string, scalar> $row Columns and values.
     */
    public function insertIgnore(string $table, array $row): bool;

    /**
     * The last insert's auto ID.
     */
    public function lastInsertId(): int;

    /**
     * A table's name with the store's prefix.
     */
    public function table(string $name): string;
}
