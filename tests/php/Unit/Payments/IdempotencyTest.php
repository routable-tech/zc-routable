<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Payments;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Payments\Idempotency;

final class IdempotencyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function keys(): iterable
    {
        yield 'inline' => [Idempotency::inlineKey('a1b2c3', 42, 'otok_abc'), 'zc-a1b2c3-42-otok_abc'];
        yield 'inline sent again with another customer' => [Idempotency::inlineKey('a1b2c3', 42, 'otok_abc', 2), 'zc-a1b2c3-42-otok_abc-c2'];
        yield 'redirect, first attempt' => [Idempotency::redirectKey('a1b2c3', 42, 1), 'zc-a1b2c3-42-r1'];
        yield 'redirect, third attempt' => [Idempotency::redirectKey('a1b2c3', 42, 3), 'zc-a1b2c3-42-r3'];
        yield 'a refund' => [Idempotency::refundKey('a1b2c3', 42, 7), 'zc-a1b2c3-42-refund-7'];
    }

    #[DataProvider('keys')]
    public function testKeys(string $key, string $want): void
    {
        $this->assertSame($want, $key);
    }

    public function testAttemptsStartAtOne(): void
    {
        $this->expectException(\LogicException::class);
        Idempotency::redirectKey('a1b2c3', 42, 0);
    }

    public function testTheInstallIdIsNeeded(): void
    {
        $this->expectException(\LogicException::class);
        Idempotency::inlineKey('', 42, 'otok_abc');
    }

    public function testTheFingerprintIsTheAmountAndCurrency(): void
    {
        $this->assertSame('1999:EUR', Idempotency::fingerprint(1999, 'eur'));
    }
}
