<?php

/**
 * What a release must be before the release workflow tags it.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Tools;

/**
 * A new X.Y.Z, above every released version (tags vX.Y.Z), the same as manifest.php's pluginVersion (vX.Y.Z, which
 * also names the zip's folder), with a "## vX.Y.Z" section of its own in CHANGELOG.md. Its notes are that section.
 */
final class ReleaseCheck
{
    private const VERSION = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/';

    private function __construct()
    {
    }

    /**
     * The command: php tools/release-check.php <X.Y.Z> <notes file> <tags file>. The tags file is the repo's tags, one a
     * line, as `git tag --list` writes them. Lists every problem and returns 1, or writes the version's changelog
     * section to the notes file and returns 0. Returns 2 when it can't run.
     *
     * @param list<string> $args The arguments after the script's name.
     * @param string $root The repo: plugin/manifest.php and CHANGELOG.md.
     * @param resource $out Where it says the version can be released.
     * @param resource $err Where its problems go.
     */
    public static function run(array $args, string $root, $out, $err): int
    {
        [$version, $notesFile, $tagsFile] = array_pad($args, 3, '');
        if (3 !== count($args) || '' === $version || '' === $notesFile || '' === $tagsFile) {
            fwrite($err, "usage: php tools/release-check.php <X.Y.Z> <notes file> <tags file>\n");

            return 2;
        }
        $tags = is_file($tagsFile) ? file($tagsFile, FILE_IGNORE_NEW_LINES) : false;
        if (false === $tags) {
            fwrite($err, "can't read the tags file {$tagsFile}\n");

            return 2;
        }
        $changelog = (string) file_get_contents($root . '/CHANGELOG.md');

        $problems = self::problems(
            $version,
            (string) file_get_contents($root . '/plugin/manifest.php'),
            $changelog,
            array_values(array_filter(array_map('trim', $tags), static fn (string $tag): bool => '' !== $tag)),
        );
        foreach ($problems as $problem) {
            fwrite($err, "::error::{$problem}\n");
        }
        if ([] !== $problems) {
            return 1;
        }
        file_put_contents($notesFile, self::notes($changelog, $version) . "\n");
        fwrite($out, "{$version} can be released\n");

        return 0;
    }

    /**
     * Every reason the version can't be released; empty when it can.
     *
     * @param list<string> $tags The repo's tags.
     * @return list<string>
     */
    public static function problems(string $version, string $manifest, string $changelog, array $tags): array
    {
        if (1 !== preg_match(self::VERSION, $version)) {
            return ["{$version} isn't a version: use X.Y.Z, like 1.4.0, without a v"];
        }
        $problems = [];

        $latest = self::latest($tags);
        if (in_array("v{$version}", $tags, true)) {
            $problems[] = "v{$version} is already released";
        } elseif (null !== $latest && version_compare($version, $latest, '<=')) {
            $problems[] = "{$version} isn't above the latest release, {$latest}";
        }

        $found = self::pluginVersion($manifest);
        if (null === $found) {
            $problems[] = 'manifest.php has no pluginVersion';
        } elseif ("v{$version}" !== $found) {
            $problems[] = "manifest.php's pluginVersion is {$found}, not v{$version}";
        }

        if (null === self::section($changelog, $version)) {
            $problems[] = "CHANGELOG.md has no \"## v{$version}\" section";
        } elseif ('' === self::notes($changelog, $version)) {
            $problems[] = "CHANGELOG.md's v{$version} section is empty";
        }

        return $problems;
    }

    /**
     * The version's section of CHANGELOG.md without its heading: the GitHub release's notes. Empty when there's none.
     */
    public static function notes(string $changelog, string $version): string
    {
        return trim(implode("\n", self::section($changelog, $version) ?? []));
    }

    /**
     * A manifest's pluginVersion, as written (with its v); null when it has none.
     */
    public static function pluginVersion(string $manifest): ?string
    {
        return 1 === preg_match("/['\"]pluginVersion['\"]\s*=>\s*['\"]([^'\"]*)['\"]/", $manifest, $found) ? $found[1] : null;
    }

    /**
     * The highest released version among tags like v1.2.3; null when there's none.
     *
     * @param list<string> $tags
     */
    private static function latest(array $tags): ?string
    {
        $versions = [];
        foreach ($tags as $tag) {
            if (str_starts_with($tag, 'v') && 1 === preg_match(self::VERSION, substr($tag, 1))) {
                $versions[] = substr($tag, 1);
            }
        }
        usort($versions, static fn (string $a, string $b): int => version_compare($a, $b));

        return [] === $versions ? null : $versions[count($versions) - 1];
    }

    /**
     * The lines under "## vX.Y.Z" (anything after the version, like " — 2026-12-08", allowed) up to the next "## "
     * heading; null when there's no such heading.
     *
     * @return list<string>|null
     */
    private static function section(string $changelog, string $version): ?array
    {
        $heading = '/^## v' . preg_quote($version, '/') . '(?![\w.-])/';
        $lines = null;
        $all = preg_split('/\R/', $changelog);
        foreach (false === $all ? [] : $all as $line) {
            if (str_starts_with($line, '## ')) {
                if (null !== $lines) {
                    break;
                }
                if (1 === preg_match($heading, $line)) {
                    $lines = [];
                }
                continue;
            }
            if (null !== $lines) {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
