<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The files the shopper's browser gets never name the gateway in anything shown: the order page's template, the
 * scripts (their strings: code names like RoutableElements and data-routable attributes aside) and the logos. The
 * text itself is checked in {@see LanguageFilesTest}, {@see \Routable\ZenCart\Tests\Unit\Checkout\CheckoutViewTest}
 * and {@see \Routable\ZenCart\Tests\Unit\Checkout\OrderPageViewTest}.
 */
final class StealthTest extends TestCase
{
    private const CATALOG = __DIR__ . '/../../../plugin/catalog/includes';

    /**
     * @return iterable<string, array{string}>
     */
    public static function scripts(): iterable
    {
        foreach (glob(self::CATALOG . '/modules/payment/routable/assets/js/*.js') ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    #[DataProvider('scripts')]
    public function testScriptStringsNeverNameTheGateway(string $file): void
    {
        $source = (string) file_get_contents($file);
        preg_match_all("/'(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\"/", (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $source), $strings);

        foreach ($strings[0] as $string) {
            $shown = (string) preg_replace('/\[?data-routable[\w-]*\]?|routable_\w+|RoutableElements/', '', $string);
            $this->assertStringNotContainsStringIgnoringCase('routable', $shown, $string);
        }
    }

    public function testTheTemplateShowsNoGatewayName(): void
    {
        $template = (string) file_get_contents(self::CATALOG . '/templates/default/templates/tpl_routable_order_default.php');
        $html = (string) preg_replace('/<\?.*?\?>/s', '', $template);

        $this->assertStringNotContainsStringIgnoringCase('routable', strip_tags($html));
    }

    public function testNoLogoNamesTheGateway(): void
    {
        $logos = glob(self::CATALOG . '/modules/payment/routable/assets/logos/*.svg') ?: [];

        $this->assertNotEmpty($logos);
        foreach ($logos as $logo) {
            $this->assertStringNotContainsStringIgnoringCase('routable', (string) file_get_contents($logo), basename($logo));
        }
    }
}
