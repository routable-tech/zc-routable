<?php

/**
 * Settings in Zen Cart's configuration table.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Settings;

use Routable\ZenCart\Db\Database;

/**
 * Reads the plugin's rows of `configuration` fresh (Zen Cart's constants hold the values the request started with).
 * A module option is only updated: the module adds its own rows when it's installed. A connection key that's
 * missing is added in group 6, Zen Cart's hidden group for module settings, so it's never listed anywhere.
 */
final class ZenSettingsStore implements SettingsStore
{
    private const HIDDEN_GROUP = 6;

    public function __construct(private readonly Database $db)
    {
    }

    public function all(): array
    {
        $rows = $this->db->select(
            'SELECT configuration_key, configuration_value FROM ' . $this->db->table('configuration') . ' WHERE configuration_key LIKE ? OR configuration_key LIKE ?',
            [Settings::MODULE_PREFIX . '%', Settings::PLUGIN_PREFIX . '%']
        );
        $known = array_merge(Settings::moduleKeys(), Settings::methodLabelKeys(), Settings::pluginKeys());
        $values = [];
        foreach ($rows as $row) {
            $key = (string) $row['configuration_key'];
            if (in_array($key, $known, true)) {
                $values[$key] = (string) $row['configuration_value'];
            }
        }

        return $values;
    }

    public function save(array $values): void
    {
        $table = $this->db->table('configuration');
        $existing = array_keys($this->all());
        foreach ($values as $key => $value) {
            if (in_array($key, $existing, true)) {
                $this->db->execute('UPDATE ' . $table . ' SET configuration_value = ?, last_modified = CURRENT_TIMESTAMP WHERE configuration_key = ?', [$value, $key]);
                continue;
            }
            if (!str_starts_with($key, Settings::PLUGIN_PREFIX)) {
                continue;
            }
            $this->db->insertIgnore('configuration', [
                'configuration_title' => $key,
                'configuration_key' => $key,
                'configuration_value' => $value,
                'configuration_description' => '',
                'configuration_group_id' => self::HIDDEN_GROUP,
                'sort_order' => 0,
            ]);
        }
    }
}
