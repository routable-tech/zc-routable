<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Fakes;

use Routable\ZenCart\Support\LogSink;

/**
 * Log lines kept in memory.
 */
final class MemoryLogSink implements LogSink
{
    /** @var list<array{string, string}> Level and line. */
    public array $lines = [];

    public function write(string $level, string $line): void
    {
        $this->lines[] = [$level, $line];
    }

    /**
     * The lines that contain a text.
     *
     * @return list<string>
     */
    public function with(string $text): array
    {
        return array_values(array_filter(array_column($this->lines, 1), static fn (string $line): bool => str_contains($line, $text)));
    }
}
