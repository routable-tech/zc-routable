<?php

/**
 * Installs and removes the payment module in Modules → Payment.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Admin;

use Routable\ZenCart\Db\Database;
use Routable\ZenCart\Db\Schema;
use Routable\ZenCart\Settings\Settings;

/**
 * Install adds each option ({@see Settings::MODULE_DEFAULTS}, in order, group 6 as every payment module's) and the
 * order statuses the plugin moves orders through: "Awaiting payment", "Payment failed" and "Refunded", each made once
 * in every language unless the store has one of that name; paid is Zen Cart's "Processing" (2). It also makes the
 * plugin's tables if they're missing.
 *
 * Upgrade adds the options a newer version has that aren't shown on their own (the methods' labels).
 *
 * Remove takes the options only: the connection (its keys and webhook), the statuses orders have, the orders and the
 * plugin's tables stay; uninstalling the plugin takes the connection.
 */
final class ModuleInstaller
{
    public const PAID_STATUS = 2;

    /** Setting → the status's name. */
    private const STATUSES = [
        Settings::PENDING_STATUS_ID => 'Awaiting payment',
        Settings::FAILED_STATUS_ID => 'Payment failed',
        Settings::REFUNDED_STATUS_ID => 'Refunded',
    ];

    /** Setting → [title, description]. */
    private const LABELS = [
        Settings::STATUS => ['Enable', 'Offer this payment method at checkout. Connect the account first: Modules → Payment → this module → Connection.'],
        Settings::TITLE => ['Checkout label', 'What shoppers see for this payment method.'],
        Settings::DESCRIPTION => ['Description', 'Shown under the label at checkout (optional).'],
        Settings::PAYMENT_LOGOS => ['Payment logos', 'Logos shown with the label.'],
        Settings::LOGO_POSITION => ['Logo position', ''],
        Settings::INTEGRATION => ['Payment form', 'Redirect: the payment page. Inline: card fields in the checkout (Pro accounts; Lite accounts always redirect).'],
        Settings::CHECKOUT_METHODS => ['Payment methods at checkout', ''],
        Settings::METHODS => ['Methods to show', "Tick only methods your account has set up: a method that isn't can't be paid with. Name each as you like, or leave it blank for its own name. Card is always last."],
        Settings::CHECKOUT_LANGUAGE => ['Checkout language', 'The payment page and card fields language.'],
        Settings::SEND_ITEMS => ['Order lines', 'Send the order lines with the payment.'],
        Settings::APPEARANCE_THEME => ['Card fields theme', 'Inline only.'],
        Settings::COLOR_PRIMARY => ['Accent colour (light)', 'Inline only, #rrggbb.'],
        Settings::COLOR_BACKGROUND => ['Background colour (light)', 'Inline only, #rrggbb.'],
        Settings::COLOR_TEXT => ['Text colour (light)', 'Inline only, #rrggbb.'],
        Settings::COLOR_TEXT_SECONDARY => ['Secondary text colour (light)', 'Inline only, #rrggbb.'],
        Settings::COLOR_PLACEHOLDER => ['Placeholder colour (light)', 'Inline only, #rrggbb.'],
        Settings::COLOR_BORDER => ['Border colour (light)', 'Inline only, #rrggbb.'],
        Settings::COLOR_DANGER => ['Error colour (light)', 'Inline only, #rrggbb.'],
        Settings::COLOR_PRIMARY_DARK => ['Accent colour (dark)', 'Inline only, #rrggbb.'],
        Settings::COLOR_BACKGROUND_DARK => ['Background colour (dark)', 'Inline only, #rrggbb.'],
        Settings::COLOR_TEXT_DARK => ['Text colour (dark)', 'Inline only, #rrggbb.'],
        Settings::COLOR_TEXT_SECONDARY_DARK => ['Secondary text colour (dark)', 'Inline only, #rrggbb.'],
        Settings::COLOR_PLACEHOLDER_DARK => ['Placeholder colour (dark)', 'Inline only, #rrggbb.'],
        Settings::COLOR_BORDER_DARK => ['Border colour (dark)', 'Inline only, #rrggbb.'],
        Settings::COLOR_DANGER_DARK => ['Error colour (dark)', 'Inline only, #rrggbb.'],
        Settings::PAID_STATUS_ID => ['Paid order status', 'The status of an order once paid.'],
        Settings::PENDING_STATUS_ID => ['Awaiting payment order status', 'The status of an order placed and not paid yet.'],
        Settings::FAILED_STATUS_ID => ['Failed order status', 'The status of an order whose payment failed.'],
        Settings::REFUNDED_STATUS_ID => ['Refunded order status', 'The status of an order refunded in full.'],
        Settings::ZONE => ['Payment zone', 'Offer this payment method only in this zone.'],
        Settings::SORT_ORDER => ['Sort order', 'Lowest is shown first.'],
        Settings::DEBUG_LOG => ['Debug log', 'Log each payment step (logs folder, routable-*.log).'],
        Settings::LOG_REQUESTS => ['Request log', 'Log all requests (card data and secrets are never logged).'],
        Settings::LOG_RESPONSES => ['Response log', 'Log all responses.'],
        Settings::LOG_WEBHOOKS => ['Webhook log', 'Log webhook activity.'],
    ];

    private const YES_NO = [Settings::STATUS, Settings::SEND_ITEMS, Settings::DEBUG_LOG, Settings::LOG_REQUESTS, Settings::LOG_RESPONSES, Settings::LOG_WEBHOOKS];
    private const MANY = [Settings::PAYMENT_LOGOS, Settings::METHODS];
    private const HIDDEN_GROUP = 6;

    /**
     * @param 'mysql'|'sqlite' $dialect
     */
    public function __construct(private readonly Database $db, private readonly string $dialect = 'mysql')
    {
    }

    /**
     * The options' configuration rows.
     *
     * @param array<string, int> $statuses Status setting → its ID.
     * @return list<array{configuration_title: string, configuration_key: string, configuration_value: string, configuration_description: string, configuration_group_id: int, sort_order: int, set_function: ?string, use_function: ?string}>
     */
    public static function rows(array $statuses): array
    {
        $rows = [];
        $order = 0;
        foreach (Settings::MODULE_DEFAULTS as $name => $default) {
            [$title, $description] = self::LABELS[$name];
            [$set, $use] = self::functions($name);
            $rows[] = [
                'configuration_title' => $title,
                'configuration_key' => Settings::configKey($name),
                'configuration_value' => isset($statuses[$name]) ? (string) $statuses[$name] : $default,
                'configuration_description' => $description,
                'configuration_group_id' => self::HIDDEN_GROUP,
                'sort_order' => ++$order,
                'set_function' => $set,
                'use_function' => $use,
            ];
        }

        foreach (Settings::methodLabels() as $name) {
            $rows[] = self::labelRow($name, ++$order);
        }

        return $rows;
    }

    public function install(): void
    {
        foreach (Schema::tables($this->dialect, $this->db->table('')) as $sql) {
            $this->db->execute($sql);
        }
        $statuses = [Settings::PAID_STATUS_ID => self::PAID_STATUS];
        foreach (self::STATUSES as $name => $label) {
            $statuses[$name] = $this->status($label);
        }
        foreach (self::rows($statuses) as $row) {
            $this->db->insertIgnore('configuration', array_filter($row, static fn ($value): bool => null !== $value));
        }
    }

    /**
     * Adds what this version's module has and an installed one hasn't: the methods' labels. Nothing saved changes.
     */
    public function upgrade(): void
    {
        $installed = $this->db->select('SELECT configuration_id FROM ' . $this->db->table('configuration') . ' WHERE configuration_key = ?', [Settings::configKey(Settings::STATUS)]);
        if ([] === $installed) {
            return;
        }
        $order = count(Settings::MODULE_DEFAULTS);
        foreach (Settings::methodLabels() as $name) {
            $this->db->insertIgnore('configuration', array_filter(self::labelRow($name, ++$order), static fn ($value): bool => null !== $value));
        }
    }

    /**
     * @return array{configuration_title: string, configuration_key: string, configuration_value: string, configuration_description: string, configuration_group_id: int, sort_order: int, set_function: ?string, use_function: ?string}
     */
    private static function labelRow(string $name, int $order): array
    {
        return [
            'configuration_title' => 'Method label',
            'configuration_key' => Settings::configKey($name),
            'configuration_value' => '',
            'configuration_description' => '',
            'configuration_group_id' => self::HIDDEN_GROUP,
            'sort_order' => $order,
            'set_function' => null,
            'use_function' => null,
        ];
    }

    public function remove(): void
    {
        $this->db->execute('DELETE FROM ' . $this->db->table('configuration') . ' WHERE configuration_key LIKE ?', [Settings::MODULE_PREFIX . '%']);
    }

    /**
     * The ID of the store's status of that name, made in every language if there's none.
     */
    private function status(string $label): int
    {
        $table = $this->db->table('orders_status');
        $found = $this->db->select('SELECT orders_status_id FROM ' . $table . ' WHERE orders_status_name = ? ORDER BY orders_status_id LIMIT 1', [$label]);
        if ([] !== $found) {
            return (int) $found[0]['orders_status_id'];
        }
        $max = $this->db->select('SELECT MAX(orders_status_id) AS id FROM ' . $table);
        $id = (int) ($max[0]['id'] ?? 0) + 1;
        foreach ($this->db->select('SELECT languages_id FROM ' . $this->db->table('languages')) as $language) {
            $this->db->insertIgnore('orders_status', ['orders_status_id' => $id, 'language_id' => (int) $language['languages_id'], 'orders_status_name' => $label, 'sort_order' => 0]);
        }

        return $id;
    }

    /**
     * An option's set_function and use_function.
     *
     * @return array{?string, ?string}
     */
    private static function functions(string $name): array
    {
        if (in_array($name, self::YES_NO, true)) {
            return ["zen_cfg_select_option(['True', 'False'], ", null];
        }
        if (str_ends_with($name, '_STATUS_ID')) {
            return ['zen_cfg_pull_down_order_statuses(', 'zen_get_order_status_name'];
        }
        if (Settings::ZONE === $name) {
            return ['zen_cfg_pull_down_zone_classes(', 'zen_get_zone_class_title'];
        }
        if (null !== Pickers::choices($name)) {
            return ['routable::' . (in_array($name, self::MANY, true) ? 'pickMany' : 'pickOne') . "('" . $name . "', ", null];
        }
        if (Settings::DESCRIPTION === $name) {
            return ['zen_cfg_textarea(', null];
        }

        return [null, null];
    }
}
