<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Settings\Endpoint;

final class EndpointTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function accepted(): iterable
    {
        yield 'a host' => ['api.example.com', 'https://api.example.com'];
        yield 'https' => ['https://api.example.com', 'https://api.example.com'];
        yield 'http becomes https' => ['http://api.example.com', 'https://api.example.com'];
        yield 'a path is dropped' => ['https://api.example.com/v1/payments', 'https://api.example.com'];
        yield 'upper case' => ['API.Example.COM', 'https://api.example.com'];
        yield 'a port' => ['api.example.com:8443', 'https://api.example.com:8443'];
        yield 'protocol relative' => ['//api.example.com', 'https://api.example.com'];
        yield 'spaces around' => ['  api.example.com  ', 'https://api.example.com'];
        yield 'a trailing dot' => ['api.example.com.', 'https://api.example.com'];
    }

    #[DataProvider('accepted')]
    public function testNormalise(string $input, string $want): void
    {
        $this->assertSame($want, Endpoint::normalise($input));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'empty' => [''];
        yield 'not api.' => ['pay.example.com'];
        yield 'another scheme' => ['ftp://api.example.com'];
        yield 'a backslash' => ['api.example.com\\x'];
        yield 'a bad label' => ['api.-bad.com'];
        yield 'one label' => ['api'];
        yield 'a port out of range' => ['api.example.com:70000'];
        yield 'user info' => ['https://user@evil.com'];
    }

    #[DataProvider('refused')]
    public function testRefused(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Endpoint::normalise($input);
    }

    public function testTheApiBaseAndCardFieldsScript(): void
    {
        $this->assertSame('https://api.example.com/v1', Endpoint::apiBase('https://api.example.com'));
        $this->assertSame('https://pay.example.com/elements/v1/elements.js', Endpoint::elementsScript('https://api.example.com'));
        $this->assertSame('https://pay.example.com', Endpoint::payOrigin('https://api.example.com/'));
        $this->assertSame('', Endpoint::elementsScript(''));
        $this->assertSame('', Endpoint::apiBase(''));
    }
}
