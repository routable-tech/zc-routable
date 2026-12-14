<?php

/**
 * Zen Cart's classes the plugin's code is typed against, as much as it uses, for PHPStan only (never loaded).
 */

// phpcs:disable

class queryFactory
{
    /**
     * @return iterable<int, array<string, mixed>>
     */
    public function Execute(string $sqlQuery, int|string|bool|null $limit = null, bool $enableCaching = false, int $cacheSeconds = 0, bool $removeFromQueryCache = false): iterable
    {
        return [];
    }

    public function affectedRows(): int
    {
        return 0;
    }

    public function insert_ID(): int|string
    {
        return 0;
    }

    public function prepare_input(string $string): string
    {
        return $string;
    }
}
