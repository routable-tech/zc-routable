<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Fakes;

use Routable\ZenCart\Settings\SettingsStore;

/**
 * Settings kept in memory; what was saved is kept apart for the assertions.
 */
final class MemorySettingsStore implements SettingsStore
{
    /** @var array<string, string> */
    public array $saved = [];

    /**
     * @param array<string, string> $values Configuration keys and values.
     */
    public function __construct(public array $values = [])
    {
    }

    public function all(): array
    {
        return $this->values;
    }

    public function save(array $values): void
    {
        $this->saved = $values + $this->saved;
        $this->values = $values + $this->values;
    }
}
