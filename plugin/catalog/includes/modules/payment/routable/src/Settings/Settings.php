<?php

/**
 * The plugin's settings.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Settings;

/**
 * Two kinds of setting, both rows of Zen Cart's `configuration` table:
 * - the payment module's options, `MODULE_PAYMENT_ROUTABLE_*`, edited in Modules → Payment and made and removed with
 *   the module ({@see self::moduleKeys()});
 * - the connection and what comes with it, `ROUTABLE_*`, set on the plugin's own admin page and never listed with the
 *   module's options, so the secret key and webhook secret are never shown ({@see self::pluginKeys()}).
 * Yes/no options hold Zen Cart's own `True` / `False`. Lists (methods, logos) hold Zen Cart's comma separated picks.
 * Values are read once ({@see self::load()}) and each change writes through the store and answers a new copy.
 */
final class Settings
{
    public const MODULE_PREFIX = 'MODULE_PAYMENT_ROUTABLE_';
    public const PLUGIN_PREFIX = 'ROUTABLE_';

    // The payment module's options.
    public const STATUS = 'STATUS';
    public const SORT_ORDER = 'SORT_ORDER';
    public const ZONE = 'ZONE';
    public const TITLE = 'TITLE';
    public const DESCRIPTION = 'DESCRIPTION';
    public const PAYMENT_LOGOS = 'PAYMENT_LOGOS';
    public const LOGO_POSITION = 'LOGO_POSITION';
    public const INTEGRATION = 'INTEGRATION';
    public const CHECKOUT_METHODS = 'CHECKOUT_METHODS';
    public const METHODS = 'METHODS';
    /** A method's label at checkout ({@see self::methodLabel()}): one option each, edited with METHODS' tick boxes. */
    private const METHOD_LABEL_PREFIX = 'METHOD_LABEL_';
    public const CHECKOUT_LANGUAGE = 'CHECKOUT_LANGUAGE';
    public const SEND_ITEMS = 'SEND_ITEMS';
    public const APPEARANCE_THEME = 'APPEARANCE_THEME';
    public const COLOR_PRIMARY = 'COLOR_PRIMARY';
    public const COLOR_BACKGROUND = 'COLOR_BACKGROUND';
    public const COLOR_TEXT = 'COLOR_TEXT';
    public const COLOR_TEXT_SECONDARY = 'COLOR_TEXT_SECONDARY';
    public const COLOR_PLACEHOLDER = 'COLOR_PLACEHOLDER';
    public const COLOR_BORDER = 'COLOR_BORDER';
    public const COLOR_DANGER = 'COLOR_DANGER';
    public const COLOR_PRIMARY_DARK = 'COLOR_PRIMARY_DARK';
    public const COLOR_BACKGROUND_DARK = 'COLOR_BACKGROUND_DARK';
    public const COLOR_TEXT_DARK = 'COLOR_TEXT_DARK';
    public const COLOR_TEXT_SECONDARY_DARK = 'COLOR_TEXT_SECONDARY_DARK';
    public const COLOR_PLACEHOLDER_DARK = 'COLOR_PLACEHOLDER_DARK';
    public const COLOR_BORDER_DARK = 'COLOR_BORDER_DARK';
    public const COLOR_DANGER_DARK = 'COLOR_DANGER_DARK';
    public const PAID_STATUS_ID = 'PAID_STATUS_ID';
    public const PENDING_STATUS_ID = 'PENDING_STATUS_ID';
    public const FAILED_STATUS_ID = 'FAILED_STATUS_ID';
    public const REFUNDED_STATUS_ID = 'REFUNDED_STATUS_ID';
    public const DEBUG_LOG = 'DEBUG_LOG';
    public const LOG_REQUESTS = 'LOG_REQUESTS';
    public const LOG_RESPONSES = 'LOG_RESPONSES';
    public const LOG_WEBHOOKS = 'LOG_WEBHOOKS';

    // The connection, set on the plugin's admin page.
    public const ENDPOINT = 'ENDPOINT';
    public const SECRET_KEY = 'SECRET_KEY';
    public const PUBLIC_KEY = 'PUBLIC_KEY';
    public const ACCOUNT_ID = 'ACCOUNT_ID';
    public const ACCOUNT_NAME = 'ACCOUNT_NAME';
    public const ACCOUNT_MODE = 'ACCOUNT_MODE';
    public const ACCOUNT_LIVEMODE = 'ACCOUNT_LIVEMODE';
    public const ACCOUNT_CHECKED_AT = 'ACCOUNT_CHECKED_AT';
    public const ROUTING_PROFILE = 'ROUTING_PROFILE';
    public const CHECKOUT_BRAND = 'CHECKOUT_BRAND';
    public const WEBHOOK_ENDPOINT_ID = 'WEBHOOK_ENDPOINT_ID';
    public const WEBHOOK_SECRET = 'WEBHOOK_SECRET';
    public const INSTALL_ID = 'INSTALL_ID';

    public const YES = 'True';
    public const NO = 'False';

    /** The payment module's options and their defaults, in the order Modules → Payment lists them. */
    public const MODULE_DEFAULTS = [
        self::STATUS => self::NO,
        self::TITLE => 'Online Card Payment',
        self::DESCRIPTION => '',
        self::PAYMENT_LOGOS => '',
        self::LOGO_POSITION => 'after',
        self::INTEGRATION => 'redirect',
        self::CHECKOUT_METHODS => 'one',
        self::METHODS => '',
        self::CHECKOUT_LANGUAGE => '',
        self::SEND_ITEMS => self::YES,
        self::APPEARANCE_THEME => 'auto',
        self::COLOR_PRIMARY => '',
        self::COLOR_BACKGROUND => '',
        self::COLOR_TEXT => '',
        self::COLOR_TEXT_SECONDARY => '',
        self::COLOR_PLACEHOLDER => '',
        self::COLOR_BORDER => '',
        self::COLOR_DANGER => '',
        self::COLOR_PRIMARY_DARK => '',
        self::COLOR_BACKGROUND_DARK => '',
        self::COLOR_TEXT_DARK => '',
        self::COLOR_TEXT_SECONDARY_DARK => '',
        self::COLOR_PLACEHOLDER_DARK => '',
        self::COLOR_BORDER_DARK => '',
        self::COLOR_DANGER_DARK => '',
        self::PAID_STATUS_ID => '2',
        self::PENDING_STATUS_ID => '0',
        self::FAILED_STATUS_ID => '0',
        self::REFUNDED_STATUS_ID => '0',
        self::ZONE => '0',
        self::SORT_ORDER => '0',
        self::DEBUG_LOG => self::NO,
        self::LOG_REQUESTS => self::NO,
        self::LOG_RESPONSES => self::NO,
        self::LOG_WEBHOOKS => self::NO,
    ];

    /** The connection's settings and their defaults. */
    public const PLUGIN_DEFAULTS = [
        self::ENDPOINT => '',
        self::SECRET_KEY => '',
        self::PUBLIC_KEY => '',
        self::ACCOUNT_ID => '',
        self::ACCOUNT_NAME => '',
        self::ACCOUNT_MODE => '',
        self::ACCOUNT_LIVEMODE => self::NO,
        self::ACCOUNT_CHECKED_AT => '',
        self::ROUTING_PROFILE => '',
        self::CHECKOUT_BRAND => '',
        self::WEBHOOK_ENDPOINT_ID => '',
        self::WEBHOOK_SECRET => '',
        self::INSTALL_ID => '',
    ];

    /** Never shown, never logged. */
    public const SECRETS = [self::SECRET_KEY, self::WEBHOOK_SECRET];

    /** @var array<string, string> By configuration key. */
    private array $values;

    /**
     * @param array<string, string> $values Saved values by configuration key; others are ignored.
     */
    public function __construct(array $values, private readonly ?SettingsStore $store = null)
    {
        $this->values = [];
        foreach (self::names() as $name) {
            $key = self::configKey($name);
            $value = $values[$key] ?? null;
            $this->values[$key] = is_scalar($value) ? (string) $value : self::defaultOf($name);
        }
    }

    /**
     * The saved settings.
     */
    public static function load(SettingsStore $store): self
    {
        return new self($store->all(), $store);
    }

    /**
     * Every setting's name.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_merge(array_keys(self::MODULE_DEFAULTS), self::methodLabels(), array_keys(self::PLUGIN_DEFAULTS));
    }

    /**
     * A setting's configuration key.
     *
     * @throws \InvalidArgumentException Not a setting.
     */
    public static function configKey(string $name): string
    {
        if (array_key_exists($name, self::MODULE_DEFAULTS) || in_array($name, self::methodLabels(), true)) {
            return self::MODULE_PREFIX . $name;
        }
        if (array_key_exists($name, self::PLUGIN_DEFAULTS)) {
            return self::PLUGIN_PREFIX . $name;
        }

        throw new \InvalidArgumentException(sprintf('Unknown setting "%s".', $name));
    }

    /**
     * The payment module's configuration keys, as its `keys()` lists them.
     *
     * @return list<string>
     */
    public static function moduleKeys(): array
    {
        return array_map(static fn (string $name): string => self::MODULE_PREFIX . $name, array_keys(self::MODULE_DEFAULTS));
    }

    /**
     * The setting holding a method's label at checkout, '' for the method's own name.
     */
    public static function methodLabel(string $id): string
    {
        return self::METHOD_LABEL_PREFIX . strtoupper($id);
    }

    /**
     * Every method's label setting.
     *
     * @return list<string>
     */
    public static function methodLabels(): array
    {
        return array_map(self::methodLabel(...), array_keys(Method::all()));
    }

    /**
     * The labels' configuration keys. They're the module's, but not among {@see self::moduleKeys()}: the methods'
     * tick boxes show them.
     *
     * @return list<string>
     */
    public static function methodLabelKeys(): array
    {
        return array_map(static fn (string $name): string => self::MODULE_PREFIX . $name, self::methodLabels());
    }

    /**
     * The connection's configuration keys.
     *
     * @return list<string>
     */
    public static function pluginKeys(): array
    {
        return array_map(static fn (string $name): string => self::PLUGIN_PREFIX . $name, array_keys(self::PLUGIN_DEFAULTS));
    }

    /**
     * A setting's default.
     */
    public static function defaultOf(string $name): string
    {
        self::configKey($name);

        return self::MODULE_DEFAULTS[$name] ?? self::PLUGIN_DEFAULTS[$name] ?? '';
    }

    /**
     * A setting's value.
     */
    public function get(string $name): string
    {
        return $this->values[self::configKey($name)];
    }

    /**
     * Whether a yes/no setting is yes.
     */
    public function yes(string $name): bool
    {
        return self::YES === $this->get($name);
    }

    /**
     * A list setting's items, trimmed, blanks dropped.
     *
     * @return list<string>
     */
    public function list(string $name): array
    {
        // Zen Cart saves "--none--" when no box is ticked.
        return array_values(array_filter(array_map('trim', explode(',', $this->get($name))), static fn (string $item): bool => '' !== $item && '--none--' !== $item));
    }

    /**
     * A status ID setting, 0 when unset.
     */
    public function statusId(string $name): int
    {
        $value = $this->get($name);

        return ctype_digit($value) ? (int) $value : 0;
    }

    /**
     * Saves changes and answers the settings with them.
     *
     * @param array<string, string> $changes By setting name.
     */
    public function update(array $changes): self
    {
        $byKey = [];
        foreach ($changes as $name => $value) {
            $byKey[self::configKey((string) $name)] = $value;
        }
        $this->store?->save($byKey);

        return new self($byKey + $this->values, $this->store);
    }

    /**
     * The saved API origin.
     */
    public function endpoint(): string
    {
        return $this->get(self::ENDPOINT);
    }

    /**
     * The saved secret key.
     */
    public function secretKey(): string
    {
        return $this->get(self::SECRET_KEY);
    }

    /**
     * The saved public key.
     */
    public function publicKey(): string
    {
        return $this->get(self::PUBLIC_KEY);
    }

    /**
     * Whether an account is connected.
     */
    public function isConnected(): bool
    {
        return '' !== $this->endpoint() && '' !== $this->secretKey() && '' !== $this->get(self::ACCOUNT_ID);
    }

    /**
     * Whether the account is Pro (card fields open to it).
     */
    public function isPro(): bool
    {
        return 'pro' === $this->get(self::ACCOUNT_MODE);
    }

    /**
     * `inline` (card fields at checkout, Pro only) or `redirect` (the payment page).
     */
    public function integration(): string
    {
        return $this->isPro() && 'inline' === $this->get(self::INTEGRATION) ? 'inline' : 'redirect';
    }

    /**
     * The store's install ID.
     */
    public function installId(): string
    {
        return $this->get(self::INSTALL_ID);
    }

    /**
     * The settings with an install ID, made and saved now if there's none.
     */
    public function ensureInstallId(): self
    {
        if ('' !== $this->installId()) {
            return $this;
        }

        return $this->update([self::INSTALL_ID => bin2hex(random_bytes(6))]);
    }

    /**
     * The values, secrets hidden.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        $all = $this->values;
        foreach (self::SECRETS as $name) {
            $key = self::configKey($name);
            if ('' !== $all[$key]) {
                $all[$key] = '[redacted]';
            }
        }

        return $all;
    }
}
