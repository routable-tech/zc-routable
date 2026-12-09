<?php

/**
 * Where settings are kept.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Settings;

/**
 * Zen Cart's `configuration` table in the store ({@see ZenSettingsStore}); memory in the tests.
 */
interface SettingsStore
{
    /**
     * The plugin's configuration keys and values.
     *
     * @return array<string, string>
     */
    public function all(): array;

    /**
     * Saves values by configuration key.
     *
     * @param array<string, string> $values
     */
    public function save(array $values): void;
}
