<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Admin\ModuleInstaller;
use Routable\ZenCart\Admin\Pickers;
use Routable\ZenCart\Db\Schema;
use Routable\ZenCart\Settings\CheckoutMethods;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Settings\ZenSettingsStore;
use Routable\ZenCart\Tests\Fakes\SqliteDatabase;

/**
 * Installing and removing the payment module in Modules → Payment.
 */
final class ModuleInstallerTest extends TestCase
{
    private SqliteDatabase $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new SqliteDatabase();
        $this->db->execute("INSERT INTO orders_status (orders_status_id, language_id, orders_status_name) VALUES (1, 1, 'Pending'), (2, 1, 'Processing'), (3, 1, 'Delivered')");
    }

    private function installer(): ModuleInstaller
    {
        return new ModuleInstaller($this->db, 'sqlite');
    }

    /**
     * @return array<string, array<string, string|null>>
     */
    private function rows(): array
    {
        $rows = [];
        foreach ($this->db->select("SELECT * FROM configuration WHERE configuration_key LIKE 'MODULE_PAYMENT_ROUTABLE_%' ORDER BY sort_order") as $row) {
            $rows[(string) $row['configuration_key']] = $row;
        }

        return $rows;
    }

    private function statusNamed(string $name): int
    {
        return (int) $this->db->value('SELECT orders_status_id FROM orders_status WHERE orders_status_name = ?', [$name]);
    }

    public function testInstallAddsEveryOptionInOrderWithItsDefault(): void
    {
        $this->installer()->install();

        $rows = $this->rows();
        $this->assertSame(array_merge(Settings::moduleKeys(), Settings::methodLabelKeys()), array_keys($rows), 'every option, in the order Settings lists them, then the methods\' labels');
        foreach (Settings::MODULE_DEFAULTS as $name => $default) {
            $row = $rows[Settings::configKey($name)];
            $this->assertSame('6', $row['configuration_group_id'], $name);
            $this->assertNotSame('', $row['configuration_title'], $name);
            if (!str_ends_with($name, '_STATUS_ID')) {
                $this->assertSame($default, $row['configuration_value'], $name);
            }
        }
    }

    public function testInstallAddsTheStatusesOnceAndSetsThem(): void
    {
        $this->installer()->install();
        $this->installer()->remove();
        $this->installer()->install();

        $settings = Settings::load(new ZenSettingsStore($this->db));
        $this->assertSame(2, $settings->statusId(Settings::PAID_STATUS_ID), 'paid: Zen Cart\'s Processing');
        $this->assertSame(4, $settings->statusId(Settings::PENDING_STATUS_ID));
        $this->assertSame(5, $settings->statusId(Settings::FAILED_STATUS_ID));
        $this->assertSame(6, $settings->statusId(Settings::REFUNDED_STATUS_ID));
        $this->assertSame(4, $this->statusNamed('Awaiting payment'));
        $this->assertSame(5, $this->statusNamed('Payment failed'));
        $this->assertSame(6, $this->statusNamed('Refunded'));
        $this->assertSame('6', $this->db->value('SELECT COUNT(*) FROM orders_status'), 'made once');
    }

    public function testAStatusTheStoreHasIsUsedAndEveryLanguageGetsTheNewOnes(): void
    {
        $this->db->execute("INSERT INTO languages (name, code) VALUES ('Deutsch', 'de')");
        $this->db->execute("INSERT INTO orders_status (orders_status_id, language_id, orders_status_name) VALUES (9, 1, 'Refunded'), (9, 2, 'Erstattet')");

        $this->installer()->install();

        $settings = Settings::load(new ZenSettingsStore($this->db));
        $this->assertSame(9, $settings->statusId(Settings::REFUNDED_STATUS_ID));
        $this->assertSame(10, $settings->statusId(Settings::PENDING_STATUS_ID));
        $this->assertSame(['1', '2'], array_column($this->db->select('SELECT language_id FROM orders_status WHERE orders_status_id = 10 ORDER BY language_id'), 'language_id'));
    }

    public function testInstallMakesThePluginsTables(): void
    {
        foreach (array_keys(Schema::tables('sqlite')) as $table) {
            $this->db->execute('DROP TABLE ' . $table);
        }

        $this->installer()->install();

        foreach (array_keys(Schema::tables('sqlite')) as $table) {
            $this->assertSame('0', $this->db->value('SELECT COUNT(*) FROM ' . $table), $table);
        }
    }

    public function testRemoveTakesTheOptionsAndKeepsTheConnectionStatusesAndOrders(): void
    {
        $this->installer()->install();
        (new ZenSettingsStore($this->db))->save(['ROUTABLE_ENDPOINT' => 'https://api.example.com']);
        $orderId = $this->db->addOrder();

        $this->installer()->remove();

        $this->assertSame([], $this->rows());
        $this->assertSame('https://api.example.com', $this->db->value("SELECT configuration_value FROM configuration WHERE configuration_key = 'ROUTABLE_ENDPOINT'"));
        $this->assertSame(4, $this->statusNamed('Awaiting payment'), 'orders may have it');
        $this->assertSame('1', $this->db->value('SELECT COUNT(*) FROM orders WHERE orders_id = ?', [$orderId]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pickers(): iterable
    {
        yield 'on or off' => ['STATUS', "zen_cfg_select_option(['True', 'False'], "];
        yield 'logs' => ['DEBUG_LOG', "zen_cfg_select_option(['True', 'False'], "];
        yield 'statuses' => ['PENDING_STATUS_ID', 'zen_cfg_pull_down_order_statuses('];
        yield 'zone' => ['ZONE', 'zen_cfg_pull_down_zone_classes('];
        yield 'logos' => ['PAYMENT_LOGOS', "routable::pickMany('PAYMENT_LOGOS', "];
        yield 'methods' => ['METHODS', "routable::pickMany('METHODS', "];
        yield 'integration' => ['INTEGRATION', "routable::pickOne('INTEGRATION', "];
        yield 'language' => ['CHECKOUT_LANGUAGE', "routable::pickOne('CHECKOUT_LANGUAGE', "];
        yield 'theme' => ['APPEARANCE_THEME', "routable::pickOne('APPEARANCE_THEME', "];
        yield 'logo position' => ['LOGO_POSITION', "routable::pickOne('LOGO_POSITION', "];
        yield 'one or several methods' => ['CHECKOUT_METHODS', "routable::pickOne('CHECKOUT_METHODS', "];
        yield 'a text' => ['TITLE', ''];
    }

    #[DataProvider('pickers')]
    public function testOptionsUseZenCartsPickers(string $name, string $start): void
    {
        $this->installer()->install();

        $set = (string) $this->rows()[Settings::configKey($name)]['set_function'];
        '' === $start ? $this->assertSame('', $set) : $this->assertStringStartsWith($start, $set);
    }

    public function testEveryPickerOffersItsDefault(): void
    {
        foreach (Settings::MODULE_DEFAULTS as $name => $default) {
            $choices = Pickers::choices($name);
            if (null === $choices) {
                continue;
            }
            $multi = in_array($name, [Settings::PAYMENT_LOGOS, Settings::METHODS], true);
            foreach ($multi ? array_filter(explode(', ', $default)) : [$default] as $value) {
                $this->assertArrayHasKey($value, $choices, $name);
            }
        }
    }

    public function testOnePickerShowsEachChoiceByItsLabelAndTicksTheSavedOne(): void
    {
        $html = Pickers::one('INTEGRATION', 'inline', 'MODULE_PAYMENT_ROUTABLE_INTEGRATION');

        $this->assertSame(
            '<div class="radio"><label><input type="radio" name="configuration[MODULE_PAYMENT_ROUTABLE_INTEGRATION]" value="redirect"> Redirect</label></div>'
            . '<div class="radio"><label><input type="radio" name="configuration[MODULE_PAYMENT_ROUTABLE_INTEGRATION]" value="inline" checked> Inline</label></div>',
            $html
        );
    }

    public function testManyPickerTicksTheSavedOnesAndSavesNoneWhenNoneIsTicked(): void
    {
        $html = Pickers::many('METHODS', 'card, ideal', 'MODULE_PAYMENT_ROUTABLE_METHODS');

        $this->assertStringContainsString('name="configuration[MODULE_PAYMENT_ROUTABLE_METHODS][]" value="card" checked> Card</label>', $html);
        $this->assertStringContainsString('value="ideal" checked> iDEAL | Wero</label>', $html);
        $this->assertStringContainsString('value="paypal"> PayPal</label>', $html);
        $this->assertStringEndsWith('<input type="hidden" name="configuration[MODULE_PAYMENT_ROUTABLE_METHODS][]" value="--none--">', $html);
    }

    public function testTheMethodsPickerHasATickALogoAndALabelForEach(): void
    {
        $settings = new Settings(['MODULE_PAYMENT_ROUTABLE_METHOD_LABEL_PAYPAL' => 'Pay "fast"']);
        $html = Pickers::methods($settings, 'card, paypal', 'MODULE_PAYMENT_ROUTABLE_METHODS');

        foreach (CheckoutMethods::ids() as $id) {
            $this->assertStringContainsString('name="configuration[MODULE_PAYMENT_ROUTABLE_METHODS][]" value="' . $id . '"', $html);
            $this->assertStringContainsString('name="configuration[MODULE_PAYMENT_ROUTABLE_METHOD_LABEL_' . strtoupper($id) . ']"', $html);
        }
        $this->assertSame(count(CheckoutMethods::ids()), substr_count($html, '<img '));
        $this->assertSame(2, substr_count($html, ' checked>'));
        $this->assertStringContainsString('value="Pay &quot;fast&quot;"', $html);
        $this->assertStringContainsString('placeholder="Klarna"', $html);
        $this->assertStringEndsWith('<input type="hidden" name="configuration[MODULE_PAYMENT_ROUTABLE_METHODS][]" value="--none--">', $html);
    }

    /** What the picker posts, saved as Zen Cart saves it, is what the checkout reads. */
    public function testALabelIsSavedAndRead(): void
    {
        $this->installer()->install();
        $this->db->execute("UPDATE configuration SET configuration_value = 'Pay later' WHERE configuration_key = 'MODULE_PAYMENT_ROUTABLE_METHOD_LABEL_KLARNA'");

        $this->assertSame('Pay later', CheckoutMethods::shownAs(Settings::load(new ZenSettingsStore($this->db)), 'klarna'));
    }

    public function testUpgradingAnInstalledModuleAddsTheLabelsAndKeepsEverything(): void
    {
        $this->installer()->install();
        $this->db->execute("DELETE FROM configuration WHERE configuration_key LIKE '%METHOD_LABEL%' AND configuration_key NOT LIKE '%KLARNA'");
        $this->db->execute("UPDATE configuration SET configuration_value = 'mine' WHERE configuration_key IN ('MODULE_PAYMENT_ROUTABLE_TITLE', 'MODULE_PAYMENT_ROUTABLE_METHOD_LABEL_KLARNA')");

        $this->installer()->upgrade();
        $this->installer()->upgrade();

        $rows = $this->rows();
        $this->assertCount(count(Settings::moduleKeys()) + count(Settings::methodLabelKeys()), $rows);
        $this->assertSame('mine', $rows['MODULE_PAYMENT_ROUTABLE_TITLE']['configuration_value']);
        $this->assertSame('mine', $rows['MODULE_PAYMENT_ROUTABLE_METHOD_LABEL_KLARNA']['configuration_value']);
        $this->assertSame('', $rows['MODULE_PAYMENT_ROUTABLE_METHOD_LABEL_CARD']['configuration_value']);
    }

    public function testUpgradingWithoutTheModuleAddsNothing(): void
    {
        $this->installer()->upgrade();

        $this->assertSame([], $this->rows());
    }

    public function testTheLabelsAreNotListedAsOptionsOfTheirOwn(): void
    {
        $this->assertSame([], array_intersect(Settings::moduleKeys(), Settings::methodLabelKeys()));
    }

    public function testPickersEscapeWhatTheyShow(): void
    {
        $html = Pickers::one('CHECKOUT_LANGUAGE', '"><script>', 'K"');

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('name="configuration[K&quot;]"', $html);
        $this->assertStringContainsString("Use the store&#039;s language", $html);
        $this->assertSame('', Pickers::one('TITLE', 'x', 'K'), 'not a picked option');
    }

    public function testNoneTickedReadsAsNoChoice(): void
    {
        $settings = new Settings(['MODULE_PAYMENT_ROUTABLE_METHODS' => '--none--', 'MODULE_PAYMENT_ROUTABLE_CHECKOUT_METHODS' => 'choose']);

        $this->assertSame([], $settings->list(Settings::METHODS));
    }

    public function testNoOptionSaysRoutableToShoppers(): void
    {
        foreach (ModuleInstaller::rows([]) as $row) {
            if (in_array($row['configuration_key'], [Settings::configKey(Settings::TITLE), Settings::configKey(Settings::DESCRIPTION)], true)) {
                $this->assertStringNotContainsStringIgnoringCase('routable', $row['configuration_value']);
            }
        }
    }
}
