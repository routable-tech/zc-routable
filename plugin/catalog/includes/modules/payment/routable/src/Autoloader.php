<?php

/**
 * The plugin's class loader: its classes and its prefixed copy of the PHP SDK, no Composer in the store.
 */

declare(strict_types=1);

namespace Routable\ZenCart;

/**
 * Namespace prefixes to folders; the longest prefix that matches owns a class. A class under
 * `Routable\ZenCart\Vendor\Routable\` is looked for in the SDK's copy only, the rest of `Routable\ZenCart\` in src/
 * only. The SDK's own names (`Routable\…`) are never loaded from here, so another plugin's copy of the SDK, at another
 * version, can't take the place of ours or be taken by it.
 */
final class Autoloader
{
    /** @var array<string, string> Prefix (with its trailing backslash) => folder, longest prefix first. */
    private array $map = [];

    private ?\Closure $callback = null;

    /**
     * @param array<string, string> $map Namespace prefix => folder.
     */
    public function __construct(array $map)
    {
        foreach ($map as $prefix => $dir) {
            $this->map[trim($prefix, '\\') . '\\'] = rtrim($dir, '/\\');
        }
        uksort($this->map, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
    }

    /**
     * The plugin's map.
     *
     * @param string $root The module's folder (`includes/modules/payment/routable`).
     */
    public static function plugin(string $root): self
    {
        $root = rtrim($root, '/\\');

        return new self([
            'Routable\\ZenCart\\' => $root . '/src',
            'Routable\\ZenCart\\Vendor\\Routable\\' => $root . '/vendor-prefixed/routable/routable-php/src',
        ]);
    }

    public function register(): void
    {
        $this->callback ??= function (string $class): void {
            $this->load($class);
        };
        spl_autoload_register($this->callback);
    }

    public function unregister(): void
    {
        if (null !== $this->callback) {
            spl_autoload_unregister($this->callback);
        }
    }

    /**
     * The file a class would be in, whether or not it exists; null when no prefix owns it.
     */
    public function file(string $class): ?string
    {
        foreach ($this->map as $prefix => $dir) {
            if (str_starts_with($class, $prefix)) {
                return $dir . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            }
        }

        return null;
    }

    /**
     * Loads a class that's ours and whose file exists.
     */
    public function load(string $class): bool
    {
        $file = $this->file($class);
        if (null === $file || !is_file($file)) {
            return false;
        }
        require_once $file;

        return true;
    }
}
