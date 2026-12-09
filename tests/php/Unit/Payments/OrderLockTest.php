<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Payments;

use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Payments\OrderLock;
use Routable\ZenCart\Tests\Fakes\SqliteDatabase;

final class OrderLockTest extends TestCase
{
    public function testOneHolderAtATimePerScope(): void
    {
        $locks = new OrderLock(new SqliteDatabase());

        $this->assertTrue($locks->acquire(7));
        $this->assertFalse($locks->acquire(7), 'held');
        $this->assertTrue($locks->acquire(8), 'another order');
        $this->assertTrue($locks->acquire(7, 60, OrderLock::STATUS), 'the status scope is its own');

        $locks->release(7);
        $this->assertTrue($locks->acquire(7), 'released');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function scopes(): iterable
    {
        yield 'paying' => ['', 'order_7'];
        yield 'changing the status' => [OrderLock::STATUS, 'status_7'];
        yield 'checking for the browser' => [OrderLock::POLL, 'poll_7'];
        yield 'an unknown scope is paying' => ['other_', 'order_7'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scopes')]
    public function testEachScopeHasItsOwnRow(string $scope, string $row): void
    {
        $db = new SqliteDatabase();

        (new OrderLock($db))->acquire(7, 60, $scope);

        $this->assertSame($row, $db->value('SELECT lock_name FROM routable_locks'));
    }

    public function testAnExpiredLockIsTakenOver(): void
    {
        $db = new SqliteDatabase();
        $db->execute('INSERT INTO routable_locks (lock_name, expires_at) VALUES (?, ?)', ['order_7', time() - 5]);

        $this->assertTrue((new OrderLock($db))->acquire(7));
        $this->assertSame((string) (time() + 60), $db->value('SELECT expires_at FROM routable_locks WHERE lock_name = ?', ['order_7']));
    }

    public function testALockStillHeldIsNotTakenOver(): void
    {
        $db = new SqliteDatabase();
        $db->execute('INSERT INTO routable_locks (lock_name, expires_at) VALUES (?, ?)', ['order_7', time() + 30]);

        $this->assertFalse((new OrderLock($db))->acquire(7));
    }
}
