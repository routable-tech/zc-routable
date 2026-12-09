<?php

/**
 * The IDs every log line of a piece of work carries.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Support;

/**
 * One trace ID per request, and the order, payment, refund and event in hand, so the lines of one checkout, status
 * check or webhook can be read together.
 */
final class LogContext
{
    public const FIELDS = ['order_id', 'payment_id', 'refund_id', 'event_id'];

    private static ?string $trace = null;

    /** @var array<string, scalar> */
    private static array $fields = [];

    /**
     * This request's trace ID (16 characters, never only digits, so it can't read as a card number).
     */
    public static function trace(): string
    {
        self::$trace ??= strtr(bin2hex(random_bytes(8)), '0123456789', 'ghijklmnop');

        return self::$trace;
    }

    /**
     * The IDs in scope.
     *
     * @return array<string, scalar>
     */
    public static function fields(): array
    {
        return self::$fields;
    }

    /**
     * Runs work with IDs in scope; the outer scope comes back after.
     *
     * @template T
     * @param array<string, mixed> $fields IDs (others are ignored).
     * @param callable(): T        $work   The work.
     * @return T
     */
    public static function with(array $fields, callable $work): mixed
    {
        $outer = self::$fields;
        foreach (self::FIELDS as $field) {
            $value = $fields[$field] ?? null;
            if (is_scalar($value) && '' !== $value) {
                self::$fields[$field] = $value;
            }
        }
        try {
            return $work();
        } finally {
            self::$fields = $outer;
        }
    }

    /**
     * A new trace and no IDs (tests).
     */
    public static function reset(): void
    {
        self::$trace = null;
        self::$fields = [];
    }
}
