<?php

/**
 * The card fields' appearance.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Settings;

/**
 * A theme (auto, light or dark) and a set of colours per theme. Auto sends both sets, so the fields follow the
 * shopper's device; a fixed theme sends only its own. Only `#rgb` / `#rrggbb` colours are sent.
 */
final class Appearance
{
    public const THEMES = ['auto', 'light', 'dark'];

    public const COLORS = [
        Settings::COLOR_PRIMARY => 'colorPrimary',
        Settings::COLOR_BACKGROUND => 'colorBackground',
        Settings::COLOR_TEXT => 'colorText',
        Settings::COLOR_TEXT_SECONDARY => 'colorTextSecondary',
        Settings::COLOR_PLACEHOLDER => 'colorPlaceholder',
        Settings::COLOR_BORDER => 'colorBorder',
        Settings::COLOR_DANGER => 'colorDanger',
    ];

    public const DARK_COLORS = [
        Settings::COLOR_PRIMARY_DARK => 'colorPrimary',
        Settings::COLOR_BACKGROUND_DARK => 'colorBackground',
        Settings::COLOR_TEXT_DARK => 'colorText',
        Settings::COLOR_TEXT_SECONDARY_DARK => 'colorTextSecondary',
        Settings::COLOR_PLACEHOLDER_DARK => 'colorPlaceholder',
        Settings::COLOR_BORDER_DARK => 'colorBorder',
        Settings::COLOR_DANGER_DARK => 'colorDanger',
    ];

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * The appearance the card fields are mounted with.
     *
     * @return array{theme: string, light?: array<string, string>, dark?: array<string, string>}
     */
    public function toArray(): array
    {
        $theme = self::sanitizeTheme($this->settings->get(Settings::APPEARANCE_THEME));
        $appearance = ['theme' => $theme];
        $light = 'dark' === $theme ? [] : $this->variables(self::COLORS);
        if ([] !== $light) {
            $appearance['light'] = $light;
        }
        $dark = 'light' === $theme ? [] : $this->variables(self::DARK_COLORS);
        if ([] !== $dark) {
            $appearance['dark'] = $dark;
        }

        return $appearance;
    }

    /**
     * The set colours of one theme.
     *
     * @param array<string, string> $colors Setting → variable.
     * @return array<string, string>
     */
    private function variables(array $colors): array
    {
        $variables = [];
        foreach ($colors as $name => $variable) {
            $color = self::sanitizeColor($this->settings->get($name));
            if ('' !== $color) {
                $variables[$variable] = $color;
            }
        }

        return $variables;
    }

    /**
     * A colour, or '' when it isn't `#rgb` / `#rrggbb`.
     */
    public static function sanitizeColor(string $value): string
    {
        $value = strtolower(trim($value));

        return 1 === preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/D', $value) ? $value : '';
    }

    /**
     * A theme, auto when it isn't one.
     */
    public static function sanitizeTheme(string $value): string
    {
        $value = strtolower(trim($value));

        return in_array($value, self::THEMES, true) ? $value : 'auto';
    }
}
