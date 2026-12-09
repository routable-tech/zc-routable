<?php

/**
 * Where log lines go.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Support;

/**
 * A file in Zen Cart's logs folder in the store ({@see FileLogSink}); memory in the tests.
 */
interface LogSink
{
    /**
     * Writes one line, already cleaned.
     */
    public function write(string $level, string $line): void;
}
