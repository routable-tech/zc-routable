<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Api\AccountInfo;

final class AccountInfoTest extends TestCase
{
    public function testReadsAnAccount(): void
    {
        $info = AccountInfo::fromArray(['object' => 'account', 'id' => 'acct_1', 'name' => 'Shop', 'mode' => 'pro', 'livemode' => false]);

        $this->assertSame(['acct_1', 'Shop', 'pro', false, true], [$info->id, $info->name, $info->mode, $info->livemode, $info->isPro()]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function notAccounts(): iterable
    {
        $good = ['object' => 'account', 'id' => 'acct_1', 'name' => 'Shop', 'mode' => 'lite', 'livemode' => true];
        yield 'another object' => [['object' => 'payment'] + $good];
        yield 'no id' => [['id' => ''] + $good];
        yield 'no name' => [['name' => null] + $good];
        yield 'an unknown mode' => [['mode' => 'hosted'] + $good];
        yield 'no livemode' => [['livemode' => 'yes'] + $good];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('notAccounts')]
    public function testRefusesWhatIsNotAnAccount(array $data): void
    {
        $this->expectException(\UnexpectedValueException::class);
        AccountInfo::fromArray($data);
    }
}
