<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Tools\ReleaseCheck;

/**
 * The release check: a new X.Y.Z above every release, the manifest's pluginVersion vX.Y.Z, and its own section in
 * CHANGELOG.md, which becomes the release's notes.
 */
final class ReleaseCheckTest extends TestCase
{
    private const CHANGELOG = "# Changelog\n\n## v0.2.0 — 2027-01-10\n\n- Payments retry.\n- Faster setup.\n\n## v0.1.0 — 2026-12-08\n\nFirst release.\n";

    private static function manifest(string $version): string
    {
        return "<?php\n\nreturn [\n    'pluginVersion' => '{$version}',\n    'pluginName' => 'Routable Payments',\n];\n";
    }

    /**
     * @param array{version?: string, manifest?: string, changelog?: string, tags?: list<string>} $change
     * @return list<string>
     */
    private static function problems(array $change = []): array
    {
        return ReleaseCheck::problems(
            $change['version'] ?? '0.2.0',
            $change['manifest'] ?? self::manifest('v0.2.0'),
            $change['changelog'] ?? self::CHANGELOG,
            $change['tags'] ?? ['v0.1.0'],
        );
    }

    public function testAReadyReleaseHasNoProblems(): void
    {
        $this->assertSame([], self::problems());
    }

    public function testTheFirstReleaseNeedsNoEarlierOne(): void
    {
        $this->assertSame([], self::problems(['tags' => []]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notVersions(): array
    {
        return [
            'with a v' => ['v0.2.0'],
            'two parts' => ['0.2'],
            'four parts' => ['0.2.0.1'],
            'a pre-release' => ['0.2.0-beta'],
            'a leading zero' => ['0.02.0'],
            'empty' => [''],
            'spaces' => [' 0.2.0'],
            'letters' => ['next'],
        ];
    }

    #[DataProvider('notVersions')]
    public function testOnlyXyzIsAVersion(string $version): void
    {
        $this->assertSame(["{$version} isn't a version: use X.Y.Z, like 1.4.0, without a v"], self::problems(['version' => $version]));
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function released(): array
    {
        return [
            'already released' => [['v0.1.0', 'v0.2.0'], 'v0.2.0 is already released'],
            'below the latest' => [['v0.3.0'], "0.2.0 isn't above the latest release, 0.3.0"],
            'latest by version, not by text' => [['v0.10.0', 'v0.9.0'], "0.2.0 isn't above the latest release, 0.10.0"],
        ];
    }

    /**
     * @param list<string> $tags
     */
    #[DataProvider('released')]
    public function testANewVersionAboveEveryRelease(array $tags, string $problem): void
    {
        $this->assertSame([$problem], self::problems(['tags' => $tags]));
    }

    public function testTagsThatArentReleasesAreIgnored(): void
    {
        $this->assertSame([], self::problems(['tags' => ['v0.1.0', 'v9.0.0-rc1', 'nightly', '9.0.0']]));
    }

    /**
     * @return array<string, array{array{manifest?: string, changelog?: string}, string}>
     */
    public static function mismatches(): array
    {
        return [
            'manifest behind' => [['manifest' => self::manifest('v0.1.0')], "manifest.php's pluginVersion is v0.1.0, not v0.2.0"],
            'manifest without the v' => [['manifest' => self::manifest('0.2.0')], "manifest.php's pluginVersion is 0.2.0, not v0.2.0"],
            'no pluginVersion' => [['manifest' => "<?php\n\nreturn ['pluginName' => 'Routable Payments'];\n"], 'manifest.php has no pluginVersion'],
            'no changelog section' => [['changelog' => "# Changelog\n\n## v0.1.0 — 2026-12-08\n\nFirst release.\n"], 'CHANGELOG.md has no "## v0.2.0" section'],
            'empty changelog section' => [['changelog' => "# Changelog\n\n## v0.2.0\n\n## v0.1.0\n\nFirst release.\n"], "CHANGELOG.md's v0.2.0 section is empty"],
            'a longer version is not this one' => [['changelog' => "# Changelog\n\n## v0.2.0.1\n\n- Other.\n"], 'CHANGELOG.md has no "## v0.2.0" section'],
            'a deeper heading is not a section' => [['changelog' => "# Changelog\n\n### v0.2.0\n\n- Other.\n"], 'CHANGELOG.md has no "## v0.2.0" section'],
        ];
    }

    /**
     * @param array{manifest?: string, changelog?: string} $change
     */
    #[DataProvider('mismatches')]
    public function testTheFilesMatchTheVersion(array $change, string $problem): void
    {
        $this->assertSame([$problem], self::problems($change));
    }

    public function testEveryProblemIsListed(): void
    {
        $problems = self::problems(['manifest' => self::manifest('v0.1.0'), 'changelog' => "# Changelog\n", 'tags' => ['v0.2.0']]);

        $this->assertSame(['v0.2.0 is already released', "manifest.php's pluginVersion is v0.1.0, not v0.2.0", 'CHANGELOG.md has no "## v0.2.0" section'], $problems);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function notes(): array
    {
        return [
            'its own lines, trimmed' => [self::CHANGELOG, '0.2.0', "- Payments retry.\n- Faster setup."],
            'the last section' => [self::CHANGELOG, '0.1.0', 'First release.'],
            'a heading without a date' => ["## v1.0.0\n\nDone.\n", '1.0.0', 'Done.'],
            'deeper headings stay in' => ["## v1.0.0\n\n### Fixed\n\n- A bug.\n\n## v0.9.0\n\nOld.\n", '1.0.0', "### Fixed\n\n- A bug."],
            'none' => [self::CHANGELOG, '0.3.0', ''],
        ];
    }

    #[DataProvider('notes')]
    public function testTheNotesAreTheVersionsSection(string $changelog, string $version, string $notes): void
    {
        $this->assertSame($notes, ReleaseCheck::notes($changelog, $version));
    }

    public function testRunWritesTheNotesWhenItCanBeReleased(): void
    {
        $root = $this->plugin(self::manifest('v0.2.0'), self::CHANGELOG);
        $notes = $root . '/notes.md';
        file_put_contents($root . '/tags.txt', "v0.1.0\n\n");

        [$code, $out, $err] = $this->check(['0.2.0', $notes, $root . '/tags.txt'], $root);

        $this->assertSame([0, "0.2.0 can be released\n", ''], [$code, $out, $err]);
        $this->assertSame("- Payments retry.\n- Faster setup.\n", file_get_contents($notes));
    }

    public function testRunListsEveryProblemAndWritesNoNotes(): void
    {
        $root = $this->plugin(self::manifest('v0.1.0'), self::CHANGELOG);
        $notes = $root . '/notes.md';
        file_put_contents($root . '/tags.txt', "v0.1.0\n");

        [$code, $out, $err] = $this->check(['0.2.0', $notes, $root . '/tags.txt'], $root);

        $this->assertSame([1, '', "::error::manifest.php's pluginVersion is v0.1.0, not v0.2.0\n"], [$code, $out, $err]);
        $this->assertFileDoesNotExist($notes);
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function cantRun(): array
    {
        return [
            'no arguments' => [[], "usage: php tools/release-check.php <X.Y.Z> <notes file> <tags file>\n"],
            'two arguments' => [['0.2.0', 'notes.md'], "usage: php tools/release-check.php <X.Y.Z> <notes file> <tags file>\n"],
            'an empty one' => [['0.2.0', '', 'tags.txt'], "usage: php tools/release-check.php <X.Y.Z> <notes file> <tags file>\n"],
            'no tags file' => [['0.2.0', 'notes.md', '/nowhere/tags.txt'], "can't read the tags file /nowhere/tags.txt\n"],
        ];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('cantRun')]
    public function testRunSaysWhenItCantRun(array $args, string $err): void
    {
        $this->assertSame([2, '', $err], $this->check($args, $this->plugin(self::manifest('v0.2.0'), self::CHANGELOG)));
    }

    public function testTheRepoIsReadyForItsOwnVersion(): void
    {
        $root = __DIR__ . '/../../../..';
        preg_match("/'pluginVersion' => 'v([^']*)'/", (string) file_get_contents($root . '/plugin/manifest.php'), $found);

        $this->assertSame([], ReleaseCheck::problems($found[1] ?? '', (string) file_get_contents($root . '/plugin/manifest.php'), (string) file_get_contents($root . '/CHANGELOG.md'), []));
    }

    /**
     * A plugin's repo in a temporary folder: plugin/manifest.php and CHANGELOG.md.
     */
    private function plugin(string $manifest, string $changelog): string
    {
        $root = sys_get_temp_dir() . '/zc-release-' . bin2hex(random_bytes(6));
        mkdir($root . '/plugin', 0o700, true);
        file_put_contents($root . '/plugin/manifest.php', $manifest);
        file_put_contents($root . '/CHANGELOG.md', $changelog);
        $this->roots[] = $root;

        return $root;
    }

    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            foreach (['/plugin/manifest.php', '/CHANGELOG.md', '/notes.md', '/tags.txt'] as $file) {
                if (is_file($root . $file)) {
                    unlink($root . $file);
                }
            }
            rmdir($root . '/plugin');
            rmdir($root);
        }
    }

    /**
     * @param list<string> $args
     * @return array{int, string, string}
     */
    private function check(array $args, string $root): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = ReleaseCheck::run($args, $root, $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }
}
