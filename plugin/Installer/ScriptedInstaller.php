<?php

/**
 * Installs, upgrades and uninstalls the plugin in Zen Cart's Plugin Manager.
 *
 * Install: needs Zen Cart 2.2.0+ (its webhook mode) and PHP 8.2+; makes the plugin's tables and the admin's
 * Modules → Routable connection page. The payment module itself is installed in Modules → Payment, as any.
 *
 * Upgrade: makes any new table, adds the installed module's new options and adds the events this version acts on to the saved webhook.
 *
 * Uninstall: removes the payment module if it's installed (its options, the webhook at Routable and the webhook file),
 * the connection's settings (keys included) and the admin page. The plugin's tables stay: they hold the orders'
 * payment records, which are kept.
 */

use Routable\ZenCart\Admin\ModuleInstaller;
use Routable\ZenCart\Db\Schema;
use Routable\ZenCart\Db\ZenDatabase;
use Routable\ZenCart\Services;
use Routable\ZenCart\Settings\Settings;
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

class ScriptedInstaller extends ScriptedInstallBase
{
    private const ADMIN_PAGE = 'modulesRoutableConnection';

    protected function executeInstall()
    {
        if (version_compare(PHP_VERSION, '8.2.0', '<')) {
            $this->errorContainer->addError(0, ROUTABLE_INSTALL_PHP_VERSION, false, ROUTABLE_INSTALL_PHP_VERSION);

            return false;
        }
        if (version_compare(zen_get_zcversion(), '2.2.0', '<')) {
            $this->errorContainer->addError(0, ROUTABLE_INSTALL_ZC_VERSION, false, ROUTABLE_INSTALL_ZC_VERSION);

            return false;
        }
        $this->load();
        foreach (Schema::tables('mysql', DB_PREFIX) as $sql) {
            if (!$this->executeInstallerSql($sql)) {
                return false;
            }
        }
        zen_deregister_admin_pages([self::ADMIN_PAGE]);
        zen_register_admin_page(self::ADMIN_PAGE, 'BOX_MODULES_ROUTABLE_CONNECTION', 'FILENAME_ROUTABLE_CONNECTION', '', 'modules', 'Y', 100);

        parent::executeInstall();

        return true;
    }

    protected function executeUpgrade($oldVersion)
    {
        $this->load();
        foreach (Schema::tables('mysql', DB_PREFIX) as $sql) {
            $this->executeInstallerSql($sql);
        }
        global $db;
        try {
            (new ModuleInstaller(new ZenDatabase($db, DB_PREFIX)))->upgrade();
        } catch (\Throwable) {
        }
        try {
            // The webhook hears the events this version acts on. Opening the connection page does it too.
            Services::forStore()->endpoints()->addEvents();
        } catch (\Throwable) {
        }
        parent::executeUpgrade($oldVersion);
    }

    protected function executeUninstall()
    {
        $this->load();
        if (defined('MODULE_PAYMENT_ROUTABLE_STATUS')) {
            require_once $this->pluginDir . '/catalog/includes/modules/payment/routable.php';
            (new routable())->remove();
        }
        $this->deleteConfigurationKeys(Settings::pluginKeys());
        zen_deregister_admin_pages([self::ADMIN_PAGE]);

        parent::executeUninstall();
    }

    private function load(): void
    {
        require_once $this->pluginDir . '/catalog/includes/modules/payment/routable/bootstrap.php';
    }
}
