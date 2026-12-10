<?php

/**
 * The payment module: Modules → Payment, the checkout's payment choice and the admin's order page.
 *
 * Zen Cart creates the order first, "Awaiting payment" (its status, {@see self::$order_status}); the observer then
 * pays it ({@see zcObserverRoutable}) and the return page, the status check and webhooks settle it. All the work is in
 * the plugin's classes (routable/src); this class is Zen Cart's way in.
 */

declare(strict_types=1);

require_once __DIR__ . '/routable/bootstrap.php';

use Routable\ZenCart\Admin\ModuleInstaller;
use Routable\ZenCart\Admin\Pickers;
use Routable\ZenCart\Admin\RefundPanel;
use Routable\ZenCart\Checkout\CheckoutView;
use Routable\ZenCart\Checkout\ZenUrls;
use Routable\ZenCart\Db\ZenDatabase;
use Routable\ZenCart\Orders\OrderKey;
use Routable\ZenCart\Payments\Items;
use Routable\ZenCart\Payments\OrderMeta;
use Routable\ZenCart\Payments\PaymentProcessor;
use Routable\ZenCart\Payments\RefundException;
use Routable\ZenCart\Services;
use Routable\ZenCart\Settings\CheckoutMethods;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\Text;

class routable extends base
{
    /** The session key of the method the shopper picked at checkout. */
    public const SESSION_METHOD = 'routable_method';

    public string $code = PaymentProcessor::MODULE;
    public string $title = '';
    public string $description = '';
    public bool $enabled = false;
    public ?int $sort_order = null;
    public int $order_status = 0;

    protected ?bool $_check = null;

    /** What the shopper submitted, for the observer once the order exists. */
    private string $cardToken = '';
    private string $method = '';

    public function __construct()
    {
        global $order;

        $this->sort_order = defined('MODULE_PAYMENT_ROUTABLE_SORT_ORDER') ? (int) MODULE_PAYMENT_ROUTABLE_SORT_ORDER : null;
        if (IS_ADMIN_FLAG === true) {
            $this->title = Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_TITLE_ADMIN', 'Routable');
            $this->description = Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_DESCRIPTION', 'Card and local payment methods.');
        }
        if (null === $this->sort_order) {
            return;
        }

        $settings = Services::forStore()->settings();
        if (IS_ADMIN_FLAG === true) {
            $this->enabled = $settings->yes(Settings::STATUS);
            $this->title .= $this->adminState($settings);
        } else {
            $this->title = Services::forStore()->view()->title();
            $this->enabled = $settings->yes(Settings::STATUS) && $settings->isConnected();
        }
        $pending = $settings->statusId(Settings::PENDING_STATUS_ID);
        $this->order_status = $pending > 0 ? $pending : (int) (defined('DEFAULT_ORDERS_STATUS_ID') ? DEFAULT_ORDERS_STATUS_ID : 1);

        if (is_object($order)) {
            $this->update_status();
        }
    }

    /**
     * Off when no method ticked for checkout is paid in the order's currency, and outside the module's zone (by the
     * billing address).
     */
    public function update_status(): void
    {
        global $order, $db;

        $settings = Services::forStore()->settings();
        if (IS_ADMIN_FLAG !== true && !CheckoutMethods::atCheckout($settings, self::checkoutCurrency())) {
            $this->enabled = false;
        }
        $zone = (int) $settings->get(Settings::ZONE);
        if (!$this->enabled || $zone < 1 || !isset($order->billing['country']['id'])) {
            return;
        }
        $check = $db->Execute(
            'SELECT zone_id FROM ' . TABLE_ZONES_TO_GEO_ZONES . ' WHERE geo_zone_id = ' . $zone
            . ' AND zone_country_id = ' . (int) $order->billing['country']['id'] . ' ORDER BY zone_id'
        );
        $inZone = false;
        while (!$check->EOF) {
            if ((int) $check->fields['zone_id'] < 1 || (int) $check->fields['zone_id'] === (int) ($order->billing['zone_id'] ?? 0)) {
                $inZone = true;
                break;
            }
            $check->MoveNext();
        }
        $this->enabled = $inZone;
    }

    /**
     * The checkout's currency: the order's, else the shopper's (Zen Cart's session), else the store's default.
     */
    private static function checkoutCurrency(): string
    {
        global $order;

        $currency = is_object($order) && is_string($order->info['currency'] ?? null) ? $order->info['currency'] : ($_SESSION['currency'] ?? (defined('DEFAULT_CURRENCY') ? DEFAULT_CURRENCY : ''));

        return strtoupper(is_string($currency) ? $currency : '');
    }

    public function javascript_validation(): string
    {
        return '';
    }

    public function selection(): array
    {
        return Services::forStore()->view()->selection($this->code, (string) ($_SESSION[self::SESSION_METHOD] ?? ''), self::checkoutCurrency());
    }

    /**
     * The confirmation page: the method picked must be one of the ticked ones.
     */
    public function pre_confirmation_check(): void
    {
        global $messageStack;

        $method = Services::forStore()->view()->method($_POST, self::checkoutCurrency());
        if (null === $method) {
            $messageStack->add_session('checkout_payment', Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_CHOOSE_METHOD', 'Please choose how to pay.'), 'error');
            zen_redirect(zen_href_link(FILENAME_CHECKOUT_PAYMENT, '', 'SSL', true, false));
        }
        $_SESSION[self::SESSION_METHOD] = $method;
    }

    public function confirmation(): array|false
    {
        $confirmation = Services::forStore()->view()->confirmation($this->pickedMethod());

        return [] === $confirmation ? false : $confirmation;
    }

    public function process_button(): string
    {
        return Services::forStore()->view()->processButton($this->pickedMethod());
    }

    /**
     * Before the order is made: the method is still a ticked one, and card fields gave a token.
     */
    public function before_process(): void
    {
        global $messageStack, $order;

        $view = Services::forStore()->view();
        $method = $view->method([CheckoutView::METHOD_FIELD => $this->pickedMethod()], self::checkoutCurrency());
        if (null === $method) {
            $messageStack->add_session('checkout_payment', Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_CHOOSE_METHOD', 'Please choose how to pay.'), 'error');
            zen_redirect(zen_href_link(FILENAME_CHECKOUT_PAYMENT, '', 'SSL', true, false));
        }
        $this->method = $method;
        // The order, its emails and its pages show the method picked.
        $this->title = $view->orderTitle($method);
        if (is_object($order) && $this->code === ($order->info['payment_module_code'] ?? '')) {
            $order->info['payment_method'] = $this->title;
        }
        $this->cardToken = '';
        if ($view->hasCardFields($method)) {
            $token = $_POST[CheckoutView::TOKEN_FIELD] ?? '';
            if (!is_string($token) || 1 !== preg_match(PaymentProcessor::TOKEN_PATTERN, $token)) {
                $messageStack->add_session('checkout_confirmation', Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_CARD_AGAIN', 'Please enter your card details again.'), 'error');
                zen_redirect(zen_href_link(FILENAME_CHECKOUT_CONFIRMATION, '', 'SSL', true, false));
            }
            $this->cardToken = $token;
        }
    }

    /**
     * The order exists: its key, and what it's made of for the payment's items.
     */
    public function after_order_create($insert_id): void
    {
        global $order, $order_totals;

        $placed = Services::forStore()->orders()->find((int) $insert_id);
        if (null === $placed) {
            return;
        }
        OrderKey::issue($placed);
        $credits = [];
        foreach ((array) $order_totals as $total) {
            $class = (string) ($total['code'] ?? '');
            if ('' !== $class && isset($GLOBALS[$class]) && is_object($GLOBALS[$class]) && !empty($GLOBALS[$class]->credit_class)) {
                $credits[] = $class;
            }
        }
        $products = is_object($order) && is_array($order->products ?? null) ? $order->products : [];
        $placed->setMeta(OrderMeta::SNAPSHOT, (string) json_encode(Items::snapshot($products, (array) $order_totals, $credits)));
        $placed->save();
    }

    public function after_process(): void
    {
        // Paid once the cart is emptied: zcObserverRoutable, at NOTIFY_HEADER_END_CHECKOUT_PROCESS.
    }

    /**
     * What the shopper submitted, for the observer.
     *
     * @return array{string, string} The card fields token and the method.
     */
    public function submitted(): array
    {
        return [$this->cardToken, $this->method];
    }

    public function get_error(): bool
    {
        return false;
    }

    public function check(): bool
    {
        global $db;

        if (null === $this->_check) {
            $found = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION . " WHERE configuration_key = 'MODULE_PAYMENT_ROUTABLE_STATUS' LIMIT 1");
            $this->_check = !$found->EOF;
        }

        return $this->_check;
    }

    public function install(): void
    {
        global $db, $messageStack;

        (new ModuleInstaller(new ZenDatabase($db, DB_PREFIX)))->install();
        $this->copyWebhookFile();
        $services = Services::forStore()->reload();
        $services->settings()->ensureInstallId();
        if ($services->settings()->isConnected()) {
            try {
                $services->endpoints()->ensure();
            } catch (\Throwable) {
                $messageStack->add_session(Text::get('ROUTABLE_ADMIN_WEBHOOK_FAILED', 'Could not set up the webhook. Please try again.'), 'warning');
            }
        }
    }

    public function remove(): void
    {
        global $db;

        Services::forStore()->endpoints()->delete();
        $file = DIR_FS_CATALOG . ZenUrls::WEBHOOK_FILE;
        if (is_file($file)) {
            unlink($file);
        }
        (new ModuleInstaller(new ZenDatabase($db, DB_PREFIX)))->remove();
    }

    public function keys(): array
    {
        return Settings::moduleKeys();
    }

    /**
     * The payment's panel on the admin's order page.
     */
    public function admin_notification($zf_order_id): string
    {
        $services = Services::forStore();
        $order = $services->orders()->find((int) $zf_order_id);
        if (null === $order || PaymentProcessor::MODULE !== $order->paymentModule()) {
            return '';
        }
        $form = zen_draw_form('routable_refund', FILENAME_ORDERS, zen_get_all_get_params(['action']) . 'action=doRefund', 'post');

        return (new RefundPanel($services->refunds()))->html($order, $form, '');
    }

    /**
     * Zen Cart's doRefund action on the order page.
     */
    public function _doRefund($oID): bool
    {
        global $messageStack;

        $services = Services::forStore();
        $order = $services->orders()->find((int) $oID);
        if (null === $order) {
            return false;
        }
        try {
            $messageStack->add_session((new RefundPanel($services->refunds()))->submit($order, $_POST), 'success');

            return true;
        } catch (RefundException $e) {
            $messageStack->add_session($e->getMessage(), 'error');

            return false;
        }
    }

    /**
     * Zen Cart's picker for an option with codes: radio buttons by label.
     */
    public static function pickOne(string $name, string $value, string $key = ''): string
    {
        return Pickers::one($name, $value, $key);
    }

    /**
     * Zen Cart's picker for a list option: tick boxes by label, the methods' with their labels at checkout.
     */
    public static function pickMany(string $name, string $value, string $key = ''): string
    {
        return Settings::METHODS === $name ? Pickers::methods(Services::forStore()->settings(), $value, $key) : Pickers::many($name, $value, $key);
    }

    private function pickedMethod(): string
    {
        $method = $_SESSION[self::SESSION_METHOD] ?? '';

        return is_string($method) ? $method : '';
    }

    /**
     * After the admin's title: the connection, and the way to it.
     */
    private function adminState(Settings $settings): string
    {
        $state = $settings->isConnected()
            ? sprintf(' (%s, %s, %s)', $settings->get(Settings::ACCOUNT_NAME), $settings->isPro() ? 'Pro' : 'Lite', $settings->yes(Settings::ACCOUNT_LIVEMODE) ? 'live' : 'test')
            : ' (' . Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_ADMIN_NOT_CONNECTED', 'not connected') . ')';
        if (defined('FILENAME_ROUTABLE_CONNECTION') && function_exists('zen_href_link')) {
            $this->description .= '<p><a href="' . zen_href_link(FILENAME_ROUTABLE_CONNECTION) . '">' . Text::get('MODULE_PAYMENT_ROUTABLE_TEXT_ADMIN_CONNECTION', 'Connection and webhook') . '</a></p>';
        }

        return htmlspecialchars($state, ENT_QUOTES, 'UTF-8');
    }

    /**
     * The webhook's file in the store's folder (encapsulated plugins can't serve one there themselves).
     */
    private function copyWebhookFile(): void
    {
        $source = __DIR__ . '/routable/' . ZenUrls::WEBHOOK_FILE;
        $target = DIR_FS_CATALOG . ZenUrls::WEBHOOK_FILE;
        $contents = file_get_contents($source);
        if (false !== $contents) {
            file_put_contents($target, $contents);
        }
    }
}
