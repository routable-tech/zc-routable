<?php

/**
 * Translated text.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Support;

/**
 * Zen Cart translates by constants its language files define. Each text the plugin shows has a constant there; the
 * English default is passed here too, so text is never blank when a language file lacks it (the tests check every
 * key used here is in the English files with this same default).
 */
final class Text
{
    private function __construct()
    {
    }

    /**
     * The constant's text, else the default.
     */
    public static function get(string $key, string $default): string
    {
        if (defined($key)) {
            $value = constant($key);
            if (is_string($value) && '' !== $value) {
                return $value;
            }
        }

        return $default;
    }

    /**
     * The constant's text with `%s` / `%1$s` filled in.
     */
    public static function format(string $key, string $default, string|int ...$args): string
    {
        return vsprintf(self::get($key, $default), $args);
    }
}
