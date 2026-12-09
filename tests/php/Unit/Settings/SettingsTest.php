<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Tests\Fakes\MemorySettingsStore;

final class SettingsTest extends TestCase
{
    public function testDefaults(): void
    {
        $settings = new Settings([]);

        $this->assertSame('Online Card Payment', $settings->get(Settings::TITLE));
        $this->assertSame('redirect', $settings->get(Settings::INTEGRATION));
        $this->assertSame('one', $settings->get(Settings::CHECKOUT_METHODS));
        $this->assertTrue($settings->yes(Settings::SEND_ITEMS));
        $this->assertFalse($settings->yes(Settings::STATUS));
        $this->assertFalse($settings->isConnected());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function configKeys(): iterable
    {
        yield 'a checkout option' => [Settings::TITLE, 'MODULE_PAYMENT_ROUTABLE_TITLE'];
        yield 'the switch' => [Settings::STATUS, 'MODULE_PAYMENT_ROUTABLE_STATUS'];
        yield 'the secret key' => [Settings::SECRET_KEY, 'ROUTABLE_SECRET_KEY'];
        yield 'the webhook secret' => [Settings::WEBHOOK_SECRET, 'ROUTABLE_WEBHOOK_SECRET'];
        yield 'the routing profile' => [Settings::ROUTING_PROFILE, 'ROUTABLE_ROUTING_PROFILE'];
    }

    #[DataProvider('configKeys')]
    public function testEachSettingIsAConfigurationKey(string $name, string $key): void
    {
        $this->assertSame($key, Settings::configKey($name));
    }

    public function testModuleOptionsAndConnectionAreSeparate(): void
    {
        foreach (Settings::moduleKeys() as $key) {
            $this->assertStringStartsWith('MODULE_PAYMENT_ROUTABLE_', $key);
        }
        foreach (Settings::pluginKeys() as $key) {
            $this->assertStringStartsWith('ROUTABLE_', $key);
        }
        $this->assertNotContains('ROUTABLE_SECRET_KEY', Settings::moduleKeys(), 'the secret key is never listed in Modules → Payment');
    }

    public function testLoadsAndSavesThroughItsStore(): void
    {
        $store = new MemorySettingsStore(['MODULE_PAYMENT_ROUTABLE_TITLE' => 'Pay by card', 'OTHER_KEY' => 'x']);
        $settings = Settings::load($store);
        $this->assertSame('Pay by card', $settings->get(Settings::TITLE));

        $updated = $settings->update([Settings::ACCOUNT_ID => 'acct_1']);

        $this->assertSame('acct_1', $updated->get(Settings::ACCOUNT_ID));
        $this->assertSame(['ROUTABLE_ACCOUNT_ID' => 'acct_1'], $store->saved);
    }

    public function testAnUnknownSettingIsADeveloperError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Settings([]))->get('nope');
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function integrations(): iterable
    {
        yield 'redirect' => [['ROUTABLE_ACCOUNT_MODE' => 'pro'], 'redirect'];
        yield 'inline on pro' => [['ROUTABLE_ACCOUNT_MODE' => 'pro', 'MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline'], 'inline'];
        yield 'inline on lite is redirect' => [['ROUTABLE_ACCOUNT_MODE' => 'lite', 'MODULE_PAYMENT_ROUTABLE_INTEGRATION' => 'inline'], 'redirect'];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('integrations')]
    public function testInlineIsProOnly(array $values, string $want): void
    {
        $this->assertSame($want, Settings::load(new MemorySettingsStore($values))->integration());
    }

    public function testAListSettingIsReadAsItems(): void
    {
        $settings = Settings::load(new MemorySettingsStore(['MODULE_PAYMENT_ROUTABLE_METHODS' => 'card, paypal,, ideal ']));

        $this->assertSame(['card', 'paypal', 'ideal'], $settings->list(Settings::METHODS));
    }

    public function testTheInstallIdIsMadeOnce(): void
    {
        $store = new MemorySettingsStore([]);
        $first = Settings::load($store)->ensureInstallId();
        $again = Settings::load($store)->ensureInstallId();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $first->installId());
        $this->assertSame($first->installId(), $again->installId());
    }

    public function testSecretsAreHiddenWhenDumped(): void
    {
        $settings = new Settings(['ROUTABLE_SECRET_KEY' => 'sk_test_secret', 'ROUTABLE_WEBHOOK_SECRET' => 'whsec_x']);

        $dump = print_r($settings, true);

        $this->assertStringNotContainsString('sk_test_secret', $dump);
        $this->assertStringNotContainsString('whsec_x', $dump);
    }
}
