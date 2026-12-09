<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Settings\Settings;
use Routable\ZenCart\Support\LogContext;
use Routable\ZenCart\Support\Logger;
use Routable\ZenCart\Tests\Fakes\MemoryLogSink;

final class LoggerTest extends TestCase
{
    protected function tearDown(): void
    {
        LogContext::reset();
    }

    /**
     * @param array<string, string> $values
     */
    private static function logger(MemoryLogSink $sink, array $values = []): Logger
    {
        return new Logger(new Settings($values), $sink);
    }

    public function testWarningsAndErrorsAlwaysInfoOnlyWithTheDebugLog(): void
    {
        $sink = new MemoryLogSink();
        self::logger($sink)->info('quiet');
        self::logger($sink)->warning('loud');
        self::logger($sink, ['MODULE_PAYMENT_ROUTABLE_DEBUG_LOG' => 'True'])->info('now');

        $this->assertSame(['warning', 'info'], array_column($sink->lines, 0));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function redactions(): iterable
    {
        yield 'a secret key in the text' => [['note' => 'sk_live_abc123'], 'note=[redacted]'];
        yield 'a card number' => [['note' => '4242 4242 4242 4242'], 'note=[redacted]'];
        yield 'an email' => [['note' => 'ada@example.com'], 'note=[redacted]'];
        yield 'a url' => [['note' => 'https://pay.example.com/3ds/abc'], 'note=[redacted]'];
        yield 'an ip' => [['note' => '10.0.0.1'], 'note=[redacted]'];
        yield 'a card fields token' => [['note' => 'otok_abcdefghijklmnopqrstuvwx'], 'note=[redacted]'];
        yield 'a webhook secret' => [['note' => 'whsec_abc'], 'note=[redacted]'];
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('redactions')]
    public function testNeverWritesSecretsOrPersonalData(array $context, string $want): void
    {
        $sink = new MemoryLogSink();
        self::logger($sink)->warning('Something.', $context);

        $this->assertStringContainsString($want, $sink->lines[0][1]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function deniedKeys(): iterable
    {
        foreach (['secret_key', 'card_token', 'email', 'phone', 'billing_address', 'name', 'return_url', 'ip', 'password', 'signature'] as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('deniedKeys')]
    public function testDeniedKeysAreLeftOut(string $key): void
    {
        $sink = new MemoryLogSink();
        self::logger($sink)->warning('Something.', [$key => 'value', 'order_id' => 7]);

        $this->assertStringNotContainsString($key . '=', $sink->lines[0][1]);
        $this->assertStringContainsString('order_id=7', $sink->lines[0][1]);
    }

    public function testEveryLineHasTheTraceAndTheScopesIds(): void
    {
        $sink = new MemoryLogSink();
        LogContext::with(['order_id' => 9, 'payment_id' => 'pay_1'], fn () => self::logger($sink)->warning('Inside.'));
        self::logger($sink)->warning('Outside.');

        $this->assertMatchesRegularExpression('/^Inside\. trace=[g-p0-9a-f]{16} order_id=9 payment_id=pay_1$/', $sink->lines[0][1]);
        $this->assertStringNotContainsString('order_id', $sink->lines[1][1]);
    }

    public function testRequestBodiesOnlyWhenAskedAndSanitised(): void
    {
        $sink = new MemoryLogSink();
        self::logger($sink)->request('API request.', [], ['amount' => 100, 'card_token' => 'otok_x']);
        self::logger($sink, ['MODULE_PAYMENT_ROUTABLE_LOG_REQUESTS' => 'True'])->request('API request.', [], ['amount' => 100, 'card_token' => 'otok_x']);

        $this->assertCount(1, $sink->lines);
        $this->assertStringContainsString('"amount":100', $sink->lines[0][1]);
        $this->assertStringNotContainsString('otok_x', $sink->lines[0][1]);
    }

    public function testNewLinesCantForgeALine(): void
    {
        $sink = new MemoryLogSink();
        self::logger($sink)->warning("One\nTwo", ['code' => "a\r\nb"]);

        $this->assertStringNotContainsString("\n", $sink->lines[0][1]);
    }
}
