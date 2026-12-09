<?php

/**
 * Log lines in Zen Cart's logs folder.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Support;

/**
 * One file a day, `routable-YYYY-MM-DD.log`, in Zen Cart's logs folder (`DIR_FS_LOGS`, outside the web root on a
 * well set up store), so Zen Cart's log tools list it. A line that can't be written is dropped: logging never
 * stops a payment.
 */
final class FileLogSink implements LogSink
{
    public const PREFIX = 'routable-';

    public function __construct(private readonly string $directory)
    {
    }

    public function write(string $level, string $line): void
    {
        if ('' === $this->directory || !is_dir($this->directory) || !is_writable($this->directory)) {
            return;
        }
        $file = rtrim($this->directory, '/\\') . '/' . self::PREFIX . gmdate('Y-m-d') . '.log';
        @file_put_contents($file, gmdate('c') . ' ' . strtoupper($level) . ' ' . $line . "\n", FILE_APPEND | LOCK_EX);
    }
}
