<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Support\Money;

final class MoneyTest extends TestCase
{
    /**
     * @return iterable<string, array{float|int|string, string, int}>
     */
    public static function toMinor(): iterable
    {
        yield 'two decimals' => ['12.34', 'EUR', 1234];
        yield 'a float' => [12.34, 'GBP', 1234];
        yield 'an int' => [12, 'USD', 1200];
        yield 'rounds half up' => ['0.125', 'EUR', 13];
        yield 'rounds down' => ['0.124', 'EUR', 12];
        yield 'zero decimals' => ['1500.4', 'JPY', 1500];
        yield 'zero decimals rounds up' => ['1500.5', 'JPY', 1501];
        yield 'three decimals' => ['1.2345', 'KWD', 1235];
        yield 'lower case currency' => ['1.00', 'eur', 100];
        yield 'negative' => ['-5.50', 'EUR', -550];
        yield 'no whole part' => ['.5', 'EUR', 50];
        yield 'float noise' => [0.1 + 0.2, 'EUR', 30];
        yield 'a converted total' => [19.99 * 1.1765, 'EUR', 2352];
    }

    #[DataProvider('toMinor')]
    public function testToMinor(float|int|string $amount, string $currency, int $want): void
    {
        $this->assertSame($want, Money::toMinor($amount, $currency));
    }

    /**
     * @return iterable<string, array{float|string}>
     */
    public static function notNumbers(): iterable
    {
        yield 'empty' => [''];
        yield 'text' => ['abc'];
        yield 'a comma' => ['1,00'];
        yield 'infinite' => [INF];
        yield 'not a number' => [NAN];
        yield 'a dot only' => ['.'];
    }

    #[DataProvider('notNumbers')]
    public function testRefusesWhatIsNotADecimal(float|string $amount): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::toMinor($amount, 'EUR');
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function fromMinor(): iterable
    {
        yield 'two decimals' => [1234, 'EUR', '12.34'];
        yield 'under one' => [5, 'EUR', '0.05'];
        yield 'zero decimals' => [1500, 'JPY', '1500'];
        yield 'three decimals' => [1235, 'KWD', '1.235'];
        yield 'negative' => [-550, 'EUR', '-5.50'];
    }

    #[DataProvider('fromMinor')]
    public function testFromMinor(int $minor, string $currency, string $want): void
    {
        $this->assertSame($want, Money::fromMinor($minor, $currency));
    }
}
