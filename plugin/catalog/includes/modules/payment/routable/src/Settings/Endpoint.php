<?php

/**
 * The API endpoint the merchant enters.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Settings;

use Routable\ZenCart\Support\Text;

/**
 * The merchant enters the API's host (`api.example.com`), with or without a scheme or path; it's saved as its https
 * origin. The card fields script comes from the matching `pay.` host.
 */
final class Endpoint
{
    public const ELEMENTS_PATH = '/elements/v1/elements.js';

    private const LABEL = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    private function __construct()
    {
    }

    /**
     * The entered endpoint as an https origin, e.g. `https://api.example.com`.
     *
     * @throws \InvalidArgumentException Not an API host.
     */
    public static function normalise(string $input): string
    {
        $input = trim($input);
        if ('' === $input || str_contains($input, '\\')) {
            self::refuse();
        }
        if (str_starts_with($input, '//')) {
            $input = 'https:' . $input;
        } elseif (1 === preg_match('#^([a-z][a-z0-9+.\-]*)://#i', $input, $scheme)) {
            if (!in_array(strtolower($scheme[1]), ['http', 'https'], true)) {
                self::refuse();
            }
            $input = 'https://' . substr($input, strlen($scheme[0]));
        } else {
            $input = 'https://' . $input;
        }

        $parts = parse_url($input);
        if (!is_array($parts) || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            self::refuse();
        }
        $host = rtrim(strtolower($parts['host']), '.');
        if (!self::validHost($host)) {
            self::refuse();
        }

        $origin = 'https://' . $host;
        if (isset($parts['port'])) {
            $port = (int) $parts['port'];
            if ($port < 1 || $port > 65535) {
                self::refuse();
            }
            $origin .= ':' . $port;
        }

        return $origin;
    }

    /**
     * The SDK's base URL for an origin.
     */
    public static function apiBase(string $origin): string
    {
        $origin = rtrim($origin, '/');

        return '' === $origin ? '' : $origin . '/v1';
    }

    /**
     * The card fields script for an origin.
     */
    public static function elementsScript(string $origin): string
    {
        $pay = self::payOrigin($origin);

        return '' === $pay ? '' : $pay . self::ELEMENTS_PATH;
    }

    /**
     * The `pay.` origin next to the `api.` one.
     */
    public static function payOrigin(string $origin): string
    {
        $origin = rtrim($origin, '/');
        if ('' === $origin) {
            return '';
        }

        return (string) preg_replace('#^https://api\.#', 'https://pay.', $origin);
    }

    /**
     * Whether a host is an `api.` host name.
     */
    private static function validHost(string $host): bool
    {
        if (!str_starts_with($host, 'api.') || strlen($host) > 253) {
            return false;
        }
        $labels = explode('.', $host);
        if (count($labels) < 2) {
            return false;
        }
        foreach ($labels as $label) {
            if (1 !== preg_match(self::LABEL, $label)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws \InvalidArgumentException Always.
     */
    private static function refuse(): never
    {
        throw new \InvalidArgumentException(Text::get('ROUTABLE_ADMIN_ENDPOINT_INVALID', 'Enter the API endpoint, e.g. api.example.com.'));
    }
}
