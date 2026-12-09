<?php

/**
 * The plugin's services, made once per request.
 */

declare(strict_types=1);

namespace Routable\ZenCart;

use Routable\ZenCart\Admin\ConnectionService;
use Routable\ZenCart\Api\ClientFactory;
use Routable\ZenCart\Checkout\CheckoutView;
use Routable\ZenCart\Checkout\OrderPage;
use Routable\ZenCart\Checkout\OrderPageView;
use Routable\ZenCart\Checkout\PlaceOrder;
use Routable\ZenCart\Checkout\Urls;
use Routable\ZenCart\Checkout\ZenUrls;
use Routable\ZenCart\Db\Database;
use Routable\ZenCart\Db\ZenDatabase;
use Routable\ZenCart\Orders\Orders;
use Routable\ZenCart\Payments\Customers;
use Routable\ZenCart\Payments\OrderLock;
use Routable\ZenCart\Payments\PaymentProcessor;
use Routable\ZenCart\Payments\Refunds;
use Routable\ZenCart\Payments\StatusSync;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Settings\SettingsStore;
use Routable\ZenCart\Settings\ZenSettingsStore;
use Routable\ZenCart\Support\FileLogSink;
use Routable\ZenCart\Support\LogSink;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Vendor\Routable\Http\HttpClient;
use Routable\ZenCart\Webhooks\EndpointManager;
use Routable\ZenCart\Webhooks\EventHandler;
use Routable\ZenCart\Webhooks\WebhookReceiver;

/**
 * {@see self::forStore()} wires them on Zen Cart (its database, configuration, logs folder, links and session); the
 * tests wire them on fakes. The settings are read once: after the connection changes them, make the services again
 * ({@see self::reload()}).
 */
final class Services
{
    private static ?self $current = null;

    private Settings $settings;

    /** @var array<string, object> */
    private array $made = [];

    /**
     * @param string $webhookUrl Where Routable sends this store's webhooks.
     * @param string $language   The shopper's language code in Zen Cart (`$_SESSION['languages_code']`).
     */
    public function __construct(
        private readonly Database $db,
        private readonly SettingsStore $store,
        private readonly LogSink $sink,
        private readonly Urls $urls,
        private readonly string $webhookUrl,
        private readonly string $language = '',
        private readonly ?HttpClient $http = null,
    ) {
        $this->settings = Settings::load($store);
    }

    /**
     * This request's services on Zen Cart.
     */
    public static function forStore(): self
    {
        if (null === self::$current) {
            global $db;
            $database = new ZenDatabase($db, defined('DB_PREFIX') ? (string) constant('DB_PREFIX') : '');
            $logs = defined('DIR_FS_LOGS') ? (string) constant('DIR_FS_LOGS') : sys_get_temp_dir();
            $urls = ZenUrls::forStore();
            $language = isset($_SESSION['languages_code']) && is_string($_SESSION['languages_code']) ? $_SESSION['languages_code'] : '';
            self::$current = new self($database, new ZenSettingsStore($database), new FileLogSink($logs), $urls, $urls->webhook(), $language);
        }

        return self::$current;
    }

    /**
     * The services again, with the settings as saved now.
     */
    public function reload(): self
    {
        $fresh = new self($this->db, $this->store, $this->sink, $this->urls, $this->webhookUrl, $this->language, $this->http);
        if (self::$current === $this) {
            self::$current = $fresh;
        }

        return $fresh;
    }

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function db(): Database
    {
        return $this->db;
    }

    public function urls(): Urls
    {
        return $this->urls;
    }

    public function logger(): Logger
    {
        return $this->once('logger', fn (): Logger => new Logger($this->settings, $this->sink));
    }

    public function clients(): ClientFactory
    {
        return $this->once('clients', fn (): ClientFactory => new ClientFactory($this->settings, $this->logger(), $this->http));
    }

    public function locks(): OrderLock
    {
        return $this->once('locks', fn (): OrderLock => new OrderLock($this->db));
    }

    public function orders(): Orders
    {
        return $this->once('orders', fn (): Orders => new Orders($this->db));
    }

    public function customers(): Customers
    {
        return $this->once('customers', fn (): Customers => new Customers($this->settings, $this->db, $this->urls->site()));
    }

    public function status(): StatusSync
    {
        return $this->once('status', fn (): StatusSync => new StatusSync($this->clients(), $this->locks(), $this->logger(), $this->orders(), $this->settings, $this->urls->site()));
    }

    public function processor(): PaymentProcessor
    {
        return $this->once('processor', fn (): PaymentProcessor => new PaymentProcessor(
            $this->settings,
            $this->clients(),
            $this->locks(),
            $this->status(),
            $this->urls,
            $this->logger(),
            $this->customers(),
            $this->language,
        ));
    }

    public function refunds(): Refunds
    {
        return $this->once('refunds', fn (): Refunds => new Refunds($this->clients(), $this->settings, $this->locks(), $this->db, $this->logger(), $this->urls->site()));
    }

    public function placeOrder(): PlaceOrder
    {
        return $this->once('placeOrder', fn (): PlaceOrder => new PlaceOrder($this->orders(), $this->processor(), $this->urls, $this->logger()));
    }

    /**
     * The shopper's side of the module, for this shopper's language.
     */
    public function view(): CheckoutView
    {
        return $this->once('view', fn (): CheckoutView => new CheckoutView($this->settings, $this->language, dirname(__DIR__) . '/assets'));
    }

    public function orderPageView(): OrderPageView
    {
        return $this->once('orderPageView', fn (): OrderPageView => new OrderPageView($this->view(), $this->urls));
    }

    public function orderPage(): OrderPage
    {
        return $this->once('orderPage', fn (): OrderPage => new OrderPage($this->status(), $this->locks(), $this->urls));
    }

    public function receiver(): WebhookReceiver
    {
        return $this->once('receiver', fn (): WebhookReceiver => new WebhookReceiver(
            $this->settings,
            $this->logger(),
            new EventHandler($this->status(), $this->refunds(), $this->logger(), $this->orders(), $this->urls->site()),
        ));
    }

    public function endpoints(): EndpointManager
    {
        return $this->once('endpoints', fn (): EndpointManager => new EndpointManager($this->settings, $this->clients(), $this->logger(), $this->webhookUrl));
    }

    public function connection(): ConnectionService
    {
        return $this->once('connection', fn (): ConnectionService => new ConnectionService($this->settings, $this->clients(), $this->logger()));
    }

    /**
     * @template T of object
     * @param \Closure(): T $make
     * @return T
     */
    private function once(string $name, \Closure $make): object
    {
        if (!isset($this->made[$name])) {
            $this->made[$name] = $make();
        }
        /** @var T */
        return $this->made[$name];
    }
}
