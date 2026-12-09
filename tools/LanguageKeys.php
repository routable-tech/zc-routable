<?php

/**
 * The plugin's text keys and their English defaults, read from its code.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Tools;

/**
 * Every `Text::get('KEY', 'default')` and `Text::format('KEY', 'default', …)` in the plugin's PHP (its copy of the SDK
 * left out), found by PHP's own tokenizer. The language files must hold exactly these, with these defaults.
 */
final class LanguageKeys
{
    private function __construct()
    {
    }

    /**
     * @return array{keys: array<string, string>, conflicts: list<string>} Key => default, sorted; keys used with
     *                                                                      two different defaults.
     */
    public static function scan(string $dir): array
    {
        $keys = [];
        $conflicts = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = (string) $file;
            if (!str_ends_with($path, '.php') || str_contains($path, '/vendor-prefixed/')) {
                continue;
            }
            foreach (self::calls((string) file_get_contents($path)) as [$key, $default]) {
                if (isset($keys[$key]) && $keys[$key] !== $default) {
                    $conflicts[] = $key;
                }
                $keys[$key] = $default;
            }
        }
        ksort($keys);

        return ['keys' => $keys, 'conflicts' => array_values(array_unique($conflicts))];
    }

    /**
     * @return list<array{string, string}>
     */
    private static function calls(string $source): array
    {
        $tokens = array_values(array_filter(token_get_all($source), static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $calls = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) || 'Text' !== basename(str_replace('\\', '/', $token[1]))) {
                continue;
            }
            $method = $tokens[$i + 2] ?? null;
            if (!is_array($tokens[$i + 1] ?? null) || T_DOUBLE_COLON !== $tokens[$i + 1][0] || !is_array($method) || !in_array($method[1], ['get', 'format'], true) || '(' !== ($tokens[$i + 3] ?? null)) {
                continue;
            }
            $key = $tokens[$i + 4] ?? null;
            $default = $tokens[$i + 6] ?? null;
            if (is_array($key) && T_CONSTANT_ENCAPSED_STRING === $key[0] && ',' === ($tokens[$i + 5] ?? null) && is_array($default) && T_CONSTANT_ENCAPSED_STRING === $default[0]) {
                $calls[] = [self::literal($key[1]), self::literal($default[1])];
            }
        }

        return $calls;
    }

    /**
     * A PHP string literal's value.
     */
    public static function literal(string $literal): string
    {
        $inner = substr($literal, 1, -1);

        return "'" === $literal[0] ? strtr($inner, ['\\\\' => '\\', "\\'" => "'"]) : stripcslashes($inner);
    }
}
