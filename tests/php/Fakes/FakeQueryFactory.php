<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Fakes;

/**
 * Zen Cart's queryFactory, as much as {@see \Routable\ZenCart\Db\ZenDatabase} uses, over SQLite: Execute() takes
 * finished SQL (no placeholders), prepare_input() escapes as mysqli would for quotes, and INSERT IGNORE is SQLite's
 * INSERT OR IGNORE. A SELECT run again is answered from memory, as Zen Cart's is. Every SQL run is kept.
 */
final class FakeQueryFactory
{
    /** @var list<string> */
    public array $queries = [];

    private int $affected = 0;

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $remembered = [];

    public function __construct(public readonly \PDO $pdo)
    {
    }

    public function prepare_input(string $string): string
    {
        return str_replace("'", "''", $string);
    }

    /**
     * Zen Cart's Execute(): a SELECT run again in the same request is answered from memory with the rows it had the
     * first time (Zen Cart's $queryCache, always on), unless $removeFromQueryCache asks for it fresh.
     *
     * @return \ArrayIterator<int, array<string, mixed>>
     */
    public function Execute(
        string $sql,
        int|string|bool|null $limit = null,
        bool $enableCaching = false,
        int $cacheSeconds = 0,
        bool $removeFromQueryCache = false,
    ): \ArrayIterator {
        $this->queries[] = $sql;
        $select = 0 === stripos($sql, 'SELECT');
        if ($select && !$removeFromQueryCache && isset($this->remembered[$sql])) {
            return new \ArrayIterator($this->remembered[$sql]);
        }
        $run = (string) preg_replace('/^INSERT IGNORE INTO/', 'INSERT OR IGNORE INTO', $sql);
        $statement = $this->pdo->query($run);
        if (false === $statement) {
            throw new \RuntimeException('Query failed: ' . $sql);
        }
        $this->affected = $statement->rowCount();
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if ($select) {
            $this->remembered[$sql] = $rows;
        }

        return new \ArrayIterator($rows);
    }

    public function affectedRows(): int
    {
        return $this->affected;
    }

    public function insert_ID(): int
    {
        return (int) $this->pdo->lastInsertId();
    }
}
