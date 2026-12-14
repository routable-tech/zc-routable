<?php

/**
 * What the plugin's zip must be before it's released.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Tools;

/**
 * One Routable/vX.Y.Z/ folder (as Zen Cart's zc_plugins/ wants it) whose manifest.php says that version; only the
 * plugin's runtime files and the prefixed SDK's source and licence, all it needs there; and no shipped PHP naming the
 * SDK without the Routable\ZenCart\Vendor\ prefix.
 */
final class ZipCheck
{
    /**
     * A name in the SDK's own namespace: Routable\X, \Routable\X or 'Routable\\X' where X isn't ZenCart, or the
     * namespace Routable itself.
     */
    public const UNPREFIXED = '/(?<![\w\\\\])\\\\?Routable\\\\{1,2}(?!ZenCart\b)[A-Z]\w*|\bnamespace\s+Routable\s*[;{]/';

    /** Files the plugin can't work without, under its version folder. */
    public const REQUIRED = [
        'manifest.php',
        'LICENSE',
        'Installer/ScriptedInstaller.php',
        'admin/routable_connection.php',
        'catalog/includes/classes/observers/auto.routable.php',
        'catalog/includes/classes/ajax/zcRoutableStatus.php',
        'catalog/includes/languages/english/modules/payment/lang.routable.php',
        'catalog/includes/modules/payment/routable.php',
        'catalog/includes/modules/payment/routable/bootstrap.php',
        'catalog/includes/modules/payment/routable/assets/js/checkout.js',
        'catalog/includes/modules/payment/routable/assets/js/confirm.js',
        'catalog/includes/modules/payment/routable/assets/js/pay.js',
        'catalog/includes/modules/payment/routable/assets/css/order.css',
        'catalog/includes/modules/payment/routable/routable_webhook.php',
        'catalog/includes/modules/payment/routable/vendor-prefixed/routable/routable-php/LICENSE',
        'catalog/includes/modules/payment/routable/vendor-prefixed/routable/routable-php/src/RoutableClient.php',
    ];

    /** A path of folders and a file, none starting with a dot. */
    private const PATH = '(?:[^/.][^/]*/)*[^/.][^/]*';

    private function __construct()
    {
    }

    /**
     * The command: php tools/zip-check.php <zip>. Lists every problem and returns 1, or says how many files it checked
     * and returns 0. Returns 2 when it can't run.
     *
     * @param list<string> $args The arguments after the script's name.
     * @param resource $out Where it reports a good zip.
     * @param resource $err Where its problems go.
     */
    public static function run(array $args, $out, $err): int
    {
        if (1 !== count($args) || '' === $args[0]) {
            fwrite($err, "usage: php tools/zip-check.php <zip>\n");

            return 2;
        }
        $zip = new \ZipArchive();
        if (!is_file($args[0]) || true !== $zip->open($args[0], \ZipArchive::RDONLY)) {
            fwrite($err, "can't open {$args[0]} as a zip\n");

            return 2;
        }
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = (string) $zip->getNameIndex($i);
        }

        $problems = self::problems($entries, static fn (string $entry): string => (string) $zip->getFromName($entry));
        $zip->close();
        foreach ($problems as $problem) {
            fwrite($err, "::error::{$problem}\n");
        }
        if ([] !== $problems) {
            return 1;
        }
        $files = count(array_filter($entries, static fn (string $entry): bool => !str_ends_with($entry, '/')));
        fwrite($out, "{$files} files, all as they should be\n");

        return 0;
    }

    /**
     * Every reason the zip can't be shipped; empty when it can.
     *
     * @param list<string> $entries The zip's entry names (folders end with /).
     * @param callable(string): string $read The contents of an entry.
     * @return list<string>
     */
    public static function problems(array $entries, callable $read): array
    {
        $root = self::root($entries);
        if (null === $root) {
            return ['the zip has no Routable/vX.Y.Z/ folder'];
        }
        $allowed = self::allowed($root);
        $problems = [];
        foreach ($entries as $entry) {
            if (str_ends_with($entry, '/')) {
                continue;
            }
            if (1 !== preg_match($allowed, $entry)) {
                $problems[] = $entry . " shouldn't be in the zip";
                continue;
            }
            if (str_ends_with($entry, '.php') && 1 === preg_match(self::UNPREFIXED, $read($entry), $found)) {
                $problems[] = $entry . ' names the SDK without the Routable\\ZenCart\\Vendor\\ prefix: ' . $found[0];
            }
        }
        foreach (self::REQUIRED as $required) {
            if (!in_array($root . $required, $entries, true)) {
                $problems[] = 'the zip has no ' . $root . $required;
            }
        }
        if (in_array($root . 'manifest.php', $entries, true)) {
            $version = substr($root, strlen('Routable/'), -1);
            $found = ReleaseCheck::pluginVersion($read($root . 'manifest.php'));
            if (null === $found) {
                $problems[] = $root . 'manifest.php has no pluginVersion';
            } elseif ($version !== $found) {
                $problems[] = "{$root}manifest.php's pluginVersion is {$found}, not {$version}";
            }
        }

        return $problems;
    }

    /**
     * The first entry's Routable/vX.Y.Z/ folder; null when it isn't in one.
     *
     * @param list<string> $entries
     */
    private static function root(array $entries): ?string
    {
        foreach ($entries as $entry) {
            if (1 === preg_match('#^Routable/v\d+\.\d+\.\d+/#', $entry, $found)) {
                return $found[0];
            }
        }

        return null;
    }

    /**
     * The only files a zip may have: the plugin's docs and manifest; the installer's and admin's PHP; the catalog's PHP,
     * scripts, styles and logos; and from the prefixed SDK only its source, licence, readme, changelog and composer.json.
     */
    private static function allowed(string $root): string
    {
        $sdk = 'catalog/includes/modules/payment/routable/vendor-prefixed/';

        return '#^' . preg_quote($root, '#') . '(?:manifest\.php|README\.md|CHANGELOG\.md|LICENSE'
            . '|(?:Installer|admin)/' . self::PATH . '\.php'
            . '|catalog/includes/(?!modules/payment/routable/vendor-prefixed/)' . self::PATH . '\.(?:php|js|css|svg)'
            . '|' . preg_quote($sdk, '#') . 'routable/routable-php/(?:LICENSE|README\.md|CHANGELOG\.md|composer\.json|src/' . self::PATH . '\.php)'
            . ')$#';
    }
}
