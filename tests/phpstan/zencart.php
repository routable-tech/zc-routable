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
    public function Execute(string $sql): iterable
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
