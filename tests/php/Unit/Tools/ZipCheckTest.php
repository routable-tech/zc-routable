<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Tools\ZipCheck;

/**
 * The zip check: one Routable/vX.Y.Z/ folder whose manifest says that version, only the plugin's runtime files and the
 * prefixed SDK, every file it needs, and no shipped PHP naming the SDK without the prefix.
 */
final class ZipCheckTest extends TestCase
{
    private const ROOT = 'Routable/v0.2.0/';
    private const MODULE = self::ROOT . 'catalog/includes/modules/payment/routable/';
    private const SDK = self::MODULE . 'vendor-prefixed/routable/routable-php/';

    /**
     * @return array<string, string> A good zip: entry => contents.
     */
    private static function zip(): array
    {
        $files = [];
        foreach (ZipCheck::REQUIRED as $required) {
            $files[self::ROOT . $required] = "<?php\n";
        }
        $files[self::ROOT . 'manifest.php'] = "<?php\n\nreturn [\n    'pluginVersion' => 'v0.2.0',\n];\n";
        $files[self::ROOT . 'README.md'] = '# Routable';
        $files[self::ROOT . 'CHANGELOG.md'] = '# Changelog';
        $files[self::ROOT . 'Installer/languages/english/main.php'] = "<?php\n";
        $files[self::ROOT . 'admin/includes/languages/english/lang.routable_connection.php'] = "<?php\n";
        $files[self::ROOT . 'catalog/includes/classes/observers/auto.routable.php'] = "<?php\nuse Routable\\ZenCart\\Services;\n";
        $files[self::ROOT . 'catalog/includes/templates/default/templates/tpl_routable_order_default.php'] = "<?php\n";
        $files[self::MODULE . 'assets/js/checkout.js'] = '';
        $files[self::MODULE . 'assets/logos/visa.svg'] = '<svg/>';
        $files[self::MODULE . 'src/Services.php'] = "<?php\nnamespace Routable\\ZenCart;\nuse Routable\\ZenCart\\Vendor\\Routable\\RoutableClient;\n";
        $files[self::SDK . 'README.md'] = '';
        $files[self::SDK . 'CHANGELOG.md'] = '';
        $files[self::SDK . 'composer.json'] = '{}';
        $files[self::SDK . 'src/Resource/Payment.php'] = "<?php\nnamespace Routable\\ZenCart\\Vendor\\Routable\\Resource;\n";

        return $files;
    }

    /**
     * @param array<string, string> $files
     * @return list<string>
     */
    private static function problems(array $files): array
    {
        $entries = [];
        foreach (array_keys($files) as $entry) {
            for ($dir = dirname($entry); '.' !== $dir; $dir = dirname($dir)) {
                $entries[$dir . '/'] = true;
            }
            $entries[$entry] = true;
        }

        return ZipCheck::problems(array_keys($entries), static fn (string $entry): string => $files[$entry] ?? '');
    }

    public function testAGoodZipHasNoProblems(): void
    {
        $this->assertSame([], self::problems(self::zip()));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function strays(): array
    {
        return [
            'outside the plugin folder' => ['README.md'],
            'another version folder' => ['Routable/v0.1.0/manifest.php'],
            'a dot file' => [self::ROOT . '.DS_Store'],
            'a dot folder' => [self::ROOT . 'catalog/.git/config'],
            'the tests' => [self::ROOT . 'tests/php/bootstrap.php'],
            'Composer\'s loader' => [self::MODULE . 'vendor-prefixed/autoload.php'],
            'Composer\'s folder' => [self::MODULE . 'vendor-prefixed/composer/ClassLoader.php'],
            'another package' => [self::MODULE . 'vendor-prefixed/psr/log/src/LoggerInterface.php'],
            'the SDK\'s tests' => [self::SDK . 'tests/ClientTest.php'],
            'the SDK\'s non-PHP source' => [self::SDK . 'src/notes.txt'],
            'a catalog file that is not code' => [self::ROOT . 'catalog/includes/modules/payment/routable/notes.txt'],
            'an admin file that is not PHP' => [self::ROOT . 'admin/notes.md'],
            'an admin stylesheet' => [self::ROOT . 'admin/routable.css'],
            'composer.json' => [self::ROOT . 'composer.json'],
            'a zip in the zip' => [self::ROOT . 'Routable-v0.1.0.zip'],
        ];
    }

    #[DataProvider('strays')]
    public function testOnlyThePluginsRuntimeFilesShip(string $entry): void
    {
        $files = self::zip() + [$entry => ''];

        $this->assertSame([$entry . " shouldn't be in the zip"], self::problems($files));
    }

    public function testTheOrderPagesScriptsAndStylesAreRequired(): void
    {
        foreach (['assets/js/checkout.js', 'assets/js/confirm.js', 'assets/js/pay.js', 'assets/css/order.css'] as $asset) {
            $this->assertContains('catalog/includes/modules/payment/routable/' . $asset, ZipCheck::REQUIRED, $asset);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function required(): array
    {
        return array_combine(ZipCheck::REQUIRED, array_map(static fn (string $file): array => [$file], ZipCheck::REQUIRED));
    }

    #[DataProvider('required')]
    public function testEveryFileThePluginNeedsShips(string $file): void
    {
        $files = self::zip();
        unset($files[self::ROOT . $file]);

        $this->assertSame(['the zip has no ' . self::ROOT . $file], self::problems($files));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unprefixed(): array
    {
        return [
            'a use' => ["use Routable\\RoutableClient;", 'Routable\\RoutableClient'],
            'a leading backslash' => ['new \\Routable\\Resource\\Payment();', '\\Routable\\Resource'],
            'in a string' => ["class_exists('Routable\\\\RoutableClient');", 'Routable\\\\RoutableClient'],
            'the namespace itself' => ['namespace Routable;', 'namespace Routable;'],
        ];
    }

    #[DataProvider('unprefixed')]
    public function testNoShippedPhpNamesTheSdkWithoutThePrefix(string $code, string $found): void
    {
        $files = self::zip();
        $files[self::MODULE . 'src/Services.php'] = "<?php\n" . $code . "\n";

        $this->assertSame([self::MODULE . "src/Services.php names the SDK without the Routable\\ZenCart\\Vendor\\ prefix: {$found}"], self::problems($files));
    }

    public function testCodeNamesThatArentTheSdkAreFine(): void
    {
        $files = self::zip();
        $files[self::MODULE . 'src/Services.php'] = "<?php\nnamespace Routable\\ZenCart\\Admin;\n\$x = 'routable::pickOne';\nclass routable {}\n";

        $this->assertSame([], self::problems($files));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function manifests(): array
    {
        return [
            'another version' => ["<?php\nreturn ['pluginVersion' => 'v0.1.0'];\n", "Routable/v0.2.0/manifest.php's pluginVersion is v0.1.0, not v0.2.0"],
            'no version' => ["<?php\nreturn [];\n", 'Routable/v0.2.0/manifest.php has no pluginVersion'],
        ];
    }

    #[DataProvider('manifests')]
    public function testTheManifestIsTheFoldersVersion(string $manifest, string $problem): void
    {
        $files = self::zip();
        $files[self::ROOT . 'manifest.php'] = $manifest;

        $this->assertSame([$problem], self::problems($files));
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function noFolder(): array
    {
        return [
            'empty' => [[]],
            'not under Routable/' => [['wp-routable/wp-routable.php']],
            'not a version' => [['Routable/latest/manifest.php']],
        ];
    }

    /**
     * @param list<string> $entries
     */
    #[DataProvider('noFolder')]
    public function testThereIsOneVersionFolder(array $entries): void
    {
        $this->assertSame(['the zip has no Routable/vX.Y.Z/ folder'], ZipCheck::problems($entries, static fn (string $entry): string => ''));
    }

    public function testRunChecksARealZip(): void
    {
        $file = $this->write(self::zip());

        [$code, $out, $err] = $this->check([$file]);

        $this->assertSame([0, count(self::zip()) . " files, all as they should be\n", ''], [$code, $out, $err]);
    }

    public function testRunListsEveryProblem(): void
    {
        $file = $this->write(self::zip() + ['stray.txt' => '', self::ROOT . 'tests/x.php' => '']);

        [$code, $out, $err] = $this->check([$file]);

        $this->assertSame([1, '', "::error::stray.txt shouldn't be in the zip\n::error::" . self::ROOT . "tests/x.php shouldn't be in the zip\n"], [$code, $out, $err]);
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function cantRun(): array
    {
        return [
            'no arguments' => [[], "usage: php tools/zip-check.php <zip>\n"],
            'two arguments' => [['a.zip', 'b.zip'], "usage: php tools/zip-check.php <zip>\n"],
            'empty' => [[''], "usage: php tools/zip-check.php <zip>\n"],
            'no such file' => [['/nowhere/a.zip'], "can't open /nowhere/a.zip as a zip\n"],
        ];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('cantRun')]
    public function testRunSaysWhenItCantRun(array $args, string $err): void
    {
        $this->assertSame([2, '', $err], $this->check($args));
    }

    public function testANonZipCantBeOpened(): void
    {
        $file = sys_get_temp_dir() . '/zc-zip-' . bin2hex(random_bytes(6)) . '.zip';
        file_put_contents($file, 'not a zip');
        $this->files[] = $file;

        $this->assertSame([2, '', "can't open {$file} as a zip\n"], $this->check([$file]));
    }

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @param array<string, string> $files
     */
    private function write(array $files): string
    {
        $file = sys_get_temp_dir() . '/zc-zip-' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($file, \ZipArchive::CREATE));
        foreach ($files as $entry => $contents) {
            $zip->addFromString($entry, $contents);
        }
        $zip->close();
        $this->files[] = $file;

        return $file;
    }

    /**
     * @param list<string> $args
     * @return array{int, string, string}
     */
    private function check(array $args): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = ZipCheck::run($args, $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }
}
