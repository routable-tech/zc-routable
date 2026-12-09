<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Tools\LanguageKeys;

/**
 * The language files hold exactly the text the code uses, with its defaults; the shopper's never names the gateway.
 */
final class LanguageFilesTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../../plugin';
    private const MODULE = self::PLUGIN . '/catalog/includes/languages/english/modules/payment/lang.routable.php';
    private const ADMIN = self::PLUGIN . '/admin/includes/languages/english/lang.routable_connection.php';
    private const PAGE = self::PLUGIN . '/catalog/includes/languages/english/lang.routable_order.php';

    /** Module keys only the admin sees. */
    private const ADMIN_ONLY = ['MODULE_PAYMENT_ROUTABLE_TEXT_ADMIN_', 'MODULE_PAYMENT_ROUTABLE_TEXT_REFUND_', 'MODULE_PAYMENT_ROUTABLE_TEXT_TITLE_ADMIN', 'MODULE_PAYMENT_ROUTABLE_TEXT_DESCRIPTION', 'MODULE_PAYMENT_ROUTABLE_LANGUAGE_STORE'];

    /**
     * @return array<string, string>
     */
    private static function load(string $file): array
    {
        $define = require $file;
        self::assertIsArray($define);

        return $define;
    }

    /**
     * @return array<string, string>
     */
    private static function used(string $prefix): array
    {
        $scan = LanguageKeys::scan(self::PLUGIN);
        self::assertSame([], $scan['conflicts'], 'a key used with two texts');

        return array_filter($scan['keys'], static fn (string $key): bool => str_starts_with($key, $prefix), ARRAY_FILTER_USE_KEY);
    }

    public function testTheModulesFileHoldsExactlyItsKeysWithTheCodesDefaults(): void
    {
        $file = self::load(self::MODULE);
        ksort($file);

        $this->assertSame(self::used('MODULE_PAYMENT_ROUTABLE_'), $file);
    }

    public function testTheAdminPagesFileHoldsExactlyItsKeysWithTheCodesDefaults(): void
    {
        $file = self::load(self::ADMIN);
        ksort($file);

        $this->assertSame(self::used('ROUTABLE_ADMIN_'), $file);
    }

    public function testEveryKeyTheCodeUsesIsInAFile(): void
    {
        $scan = LanguageKeys::scan(self::PLUGIN)['keys'];
        $files = self::load(self::MODULE) + self::load(self::ADMIN);

        $this->assertSame([], array_keys(array_diff_key($scan, $files)));
    }

    public function testShopperTextNeverNamesTheGateway(): void
    {
        $shopper = array_filter(self::load(self::MODULE), static function (string $key): bool {
            foreach (self::ADMIN_ONLY as $prefix) {
                if (str_starts_with($key, $prefix)) {
                    return false;
                }
            }

            return true;
        }, ARRAY_FILTER_USE_KEY);
        $shopper += self::load(self::PAGE);

        $this->assertNotEmpty($shopper);
        foreach ($shopper as $key => $text) {
            $this->assertStringNotContainsStringIgnoringCase('routable', $text, $key);
        }
    }

    public function testTheScannerReadsBothKindsOfLiteral(): void
    {
        $this->assertSame("It's", LanguageKeys::literal("'It\\'s'"));
        $this->assertSame("a\\b", LanguageKeys::literal("'a\\\\b'"));
        $this->assertSame("It's\n", LanguageKeys::literal('"It\'s\n"'));
    }
}
