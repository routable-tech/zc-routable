<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Autoloader;

/**
 * The plugin's own class loader: no Composer in the store.
 */
final class AutoloaderTest extends TestCase
{
    private const ROOT = '/store/zc_plugins/Routable/v0.1.0/catalog/includes/modules/payment/routable';

    private string $dir = '';

    protected function tearDown(): void
    {
        if ('' !== $this->dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? rmdir((string) $file) : unlink((string) $file);
            }
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function classes(): iterable
    {
        yield 'a plugin class' => ['Routable\\ZenCart\\Services', 'src/Services.php'];
        yield 'a nested plugin class' => ['Routable\\ZenCart\\Payments\\StatusSync', 'src/Payments/StatusSync.php'];
        yield 'the prefixed SDK' => ['Routable\\ZenCart\\Vendor\\Routable\\RoutableClient', 'vendor-prefixed/routable/routable-php/src/RoutableClient.php'];
        yield 'a nested prefixed SDK class' => ['Routable\\ZenCart\\Vendor\\Routable\\Exception\\ApiException', 'vendor-prefixed/routable/routable-php/src/Exception/ApiException.php'];
        yield 'the SDK unprefixed: never ours' => ['Routable\\RoutableClient', null];
        yield 'another vendor' => ['Acme\\Thing', null];
        yield 'a name that only starts the same' => ['Routable\\ZenCartX\\Thing', null];
    }

    #[DataProvider('classes')]
    public function testItFindsItsClassesAndThePrefixedSdkOnly(string $class, ?string $file): void
    {
        $this->assertSame(null === $file ? null : self::ROOT . '/' . $file, Autoloader::plugin(self::ROOT . '/')->file($class));
    }

    public function testTheLongestPrefixWinsAndNeverFallsBack(): void
    {
        $this->dir = sys_get_temp_dir() . '/routable-autoload-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/src/Vendor/Routable', 0777, true);
        file_put_contents($this->dir . '/src/Vendor/Routable/Planted.php', '<?php namespace Routable\\ZenCart\\Vendor\\Routable; final class Planted {}');
        file_put_contents($this->dir . '/src/Fixture' . 'Loaded.php', '<?php namespace Routable\\ZenCart; final class FixtureLoaded {}');
        $loader = Autoloader::plugin($this->dir);

        $this->assertFalse($loader->load('Routable\\ZenCart\\Vendor\\Routable\\Planted'), 'the SDK\'s names are looked for in its copy only');
        $this->assertTrue($loader->load('Routable\\ZenCart\\FixtureLoaded'));
        $this->assertFalse($loader->load('Routable\\ZenCart\\Missing'));
    }

    public function testItRegistersAndUnregisters(): void
    {
        $before = count(spl_autoload_functions());
        $loader = Autoloader::plugin(self::ROOT);

        $loader->register();
        $this->assertCount($before + 1, spl_autoload_functions());
        $loader->unregister();
        $this->assertCount($before, spl_autoload_functions());
    }

    public function testThisCheckoutHasThePrefixedSdk(): void
    {
        $root = dirname(__DIR__, 3) . '/plugin/catalog/includes/modules/payment/routable';

        $this->assertFileExists((string) Autoloader::plugin($root)->file('Routable\\ZenCart\\Vendor\\Routable\\RoutableClient'), 'composer install runs Strauss');
    }
}
