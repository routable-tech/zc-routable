<?php

/**
 * The plugin's log.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Support;

use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Vendor\Routable\Log\LogSanitizer;

/**
 * Warnings and errors always; info lines with "Debug log" on; API request and response bodies, and webhook lines,
 * each with their own option. A line is one line: the message, then `key=value` pairs, the trace ID and the IDs in
 * scope first ({@see LogContext}). Never written: keys that name secrets or personal data (the value is left out),
 * and anything in a text that looks like a key, token, URL, email, card number or IP (replaced by `[redacted]`).
 * Bodies go through the SDK's own sanitiser first.
 */
final class Logger
{
    private const DENIED_KEYS = ['key', 'secret', 'token', 'card', 'number', 'cvc', 'authorization', 'signature', 'password', 'email', 'phone', 'address', 'name', 'url', 'ticket'];

    private const SECRET_PATTERNS = [
        '#\bhttps?://[^\s"]+#i',
        '/[^\s"=@]+@[^\s"@]+\.[^\s"@]+/',
        '/(?:sk|rk|pk)_(?:test|live)_[A-Za-z0-9]+/',
        '/whsec_[A-Za-z0-9_]+/',
        '/(?:otok|tgtok)_[A-Za-z0-9]+/',
        '/(?<![A-Za-z0-9])(?:tok|fp)_[A-Za-z0-9]+/',
        '/(?<!\d)\d(?:[ -]?\d){12,18}(?!\d)/',
        '/(?<![\d.])\d{1,3}(?:\.\d{1,3}){3}(?![\d.])/',
    ];

    private const MAX_VALUE = 200;
    private const MAX_BODY = 4000;

    public function __construct(private readonly Settings $settings, private readonly LogSink $sink)
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        if ($this->settings->yes(Settings::DEBUG_LOG)) {
            $this->write('info', $message, $context);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /**
     * An API request, with its body, when "Log requests" is on.
     *
     * @param array<string, mixed>      $context
     * @param array<string, mixed>|null $body
     */
    public function request(string $message, array $context = [], ?array $body = null): void
    {
        if ($this->settings->yes(Settings::LOG_REQUESTS)) {
            $this->write('info', $message, $context, $body);
        }
    }

    /**
     * An API answer, with its body, when "Log responses" is on.
     *
     * @param array<string, mixed>      $context
     * @param array<string, mixed>|null $body
     */
    public function response(string $message, array $context = [], ?array $body = null): void
    {
        if ($this->settings->yes(Settings::LOG_RESPONSES)) {
            $this->write('info', $message, $context, $body);
        }
    }

    /**
     * A webhook line, when "Log webhooks" is on.
     *
     * @param array<string, mixed> $context
     */
    public function webhook(string $message, array $context = []): void
    {
        if ($this->settings->yes(Settings::LOG_WEBHOOKS)) {
            $this->write('info', $message, $context);
        }
    }

    /**
     * An API error: always, a warning while it's retried; its body only with "Log responses".
     *
     * @param array<string, mixed>      $context
     * @param array<string, mixed>|null $body
     */
    public function apiError(string $message, array $context, bool $retrying, ?array $body = null): void
    {
        $this->write($retrying ? 'warning' : 'error', $message, $context, $this->settings->yes(Settings::LOG_RESPONSES) ? $body : null);
    }

    /**
     * @param array<string, mixed>      $context
     * @param array<string, mixed>|null $body
     */
    private function write(string $level, string $message, array $context, ?array $body = null): void
    {
        $line = self::clean($message);
        foreach (self::fields($context) as $key => $value) {
            $key = (string) $key;
            if (self::denied($key) || !(is_scalar($value) || null === $value)) {
                continue;
            }
            $line .= ' ' . self::clean($key) . '=' . mb_substr(self::clean(self::text($value)), 0, self::MAX_VALUE);
        }
        if (null !== $body) {
            $line .= ' body=' . self::bodyText($body);
        }
        $this->sink->write($level, $line);
    }

    /**
     * The trace, the IDs (the context's, else the scope's), then the rest.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private static function fields(array $context): array
    {
        $fields = ['trace' => LogContext::trace()];
        $scope = LogContext::fields();
        foreach (LogContext::FIELDS as $field) {
            if (isset($context[$field]) || isset($scope[$field])) {
                $fields[$field] = $context[$field] ?? $scope[$field];
            }
        }

        return $fields + $context;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function bodyText(array $body): string
    {
        $text = self::clean((string) json_encode(LogSanitizer::body($body), JSON_UNESCAPED_SLASHES));

        return mb_strlen($text) > self::MAX_BODY ? mb_substr($text, 0, self::MAX_BODY) . '[cut]' : $text;
    }

    private static function denied(string $key): bool
    {
        $key = strtolower($key);
        if ('ip' === $key) {
            return true;
        }
        foreach (self::DENIED_KEYS as $denied) {
            if (str_contains($key, $denied)) {
                return true;
            }
        }

        return false;
    }

    private static function text(bool|float|int|string|null $value): string
    {
        return match (true) {
            null === $value => 'null',
            true === $value => 'true',
            false === $value => 'false',
            default => (string) $value,
        };
    }

    private static function clean(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
        $text = (string) preg_replace(self::SECRET_PATTERNS, '[redacted]', $text);

        return trim((string) preg_replace('/ {2,}/', ' ', $text));
    }
}
