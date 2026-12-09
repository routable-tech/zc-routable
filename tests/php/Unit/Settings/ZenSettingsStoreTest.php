<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Settings\ZenSettingsStore;
use Routable\ZenCart\Tests\Fakes\SqliteDatabase;

final class ZenSettingsStoreTest extends TestCase
{
    public function testReadsOnlyThePluginsKeys(): void
    {
        $db = new SqliteDatabase();
        $db->execute("INSERT INTO configuration (configuration_key, configuration_value) VALUES ('MODULE_PAYMENT_ROUTABLE_TITLE', 'Pay'), ('ROUTABLE_ENDPOINT', 'https://api.example.com'), ('STORE_NAME', 'Shop'), ('MODULE_PAYMENT_ROUTABLEX_TITLE', 'x')");

        $this->assertSame(
            ['MODULE_PAYMENT_ROUTABLE_TITLE' => 'Pay', 'ROUTABLE_ENDPOINT' => 'https://api.example.com'],
            (new ZenSettingsStore($db))->all()
        );
    }

    public function testUpdatesKeysAndAddsTheConnectionsHidden(): void
    {
        $db = new SqliteDatabase();
        $db->execute("INSERT INTO configuration (configuration_key, configuration_value, configuration_group_id) VALUES ('MODULE_PAYMENT_ROUTABLE_TITLE', 'Pay', 6)");
        $store = new ZenSettingsStore($db);

        $store->save(['MODULE_PAYMENT_ROUTABLE_TITLE' => 'Pay by card', 'ROUTABLE_SECRET_KEY' => "sk_test_it's"]);
        $store->save(['ROUTABLE_SECRET_KEY' => 'sk_test_two']);

        $this->assertSame(['MODULE_PAYMENT_ROUTABLE_TITLE' => 'Pay by card', 'ROUTABLE_SECRET_KEY' => 'sk_test_two'], $store->all());
        $this->assertSame('6', $db->value("SELECT configuration_group_id FROM configuration WHERE configuration_key = 'ROUTABLE_SECRET_KEY'"), 'hidden with the modules\' own');
    }

    public function testAModuleOptionNotInstalledIsNotAdded(): void
    {
        $db = new SqliteDatabase();
        (new ZenSettingsStore($db))->save(['MODULE_PAYMENT_ROUTABLE_TITLE' => 'Pay']);

        $this->assertSame([], (new ZenSettingsStore($db))->all(), 'the module makes its own options when installed');
    }

    public function testRoundTripThroughSettings(): void
    {
        $db = new SqliteDatabase();
        Settings::load(new ZenSettingsStore($db))->update([Settings::ACCOUNT_ID => 'acct_1']);

        $this->assertSame('acct_1', Settings::load(new ZenSettingsStore($db))->get(Settings::ACCOUNT_ID));
    }
}
