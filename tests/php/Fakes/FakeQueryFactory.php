<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Fakes;

/**
 * Zen Cart's queryFactory, as much as {@see \Routable\ZenCart\Db\ZenDatabase} uses, over SQLite: Execute() takes
 * finished SQL (no placeholders), prepare_input() escapes as mysqli would for quotes, and INSERT IGNORE is SQLite's
 * INSERT OR IGNORE. Every SQL run is kept.
 */
final class FakeQueryFactory
{
    /** @var list<string> */
    public array $queries = [];

    private int $affected = 0;

    public function __construct(public readonly \PDO $pdo)
    {
    }

    public function prepare_input(string $string): string
    {
        return str_replace("'", "''", $string);
    }

    /**
     * @return \ArrayIterator<int, array<string, mixed>>
     */
    public function Execute(string $sql): \ArrayIterator
    {
        $this->queries[] = $sql;
        $run = (string) preg_replace('/^INSERT IGNORE INTO/', 'INSERT OR IGNORE INTO', $sql);
        $statement = $this->pdo->query($run);
        if (false === $statement) {
            throw new \RuntimeException('Query failed: ' . $sql);
        }
        $this->affected = $statement->rowCount();

        return new \ArrayIterator($statement->fetchAll(\PDO::FETCH_ASSOC));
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
