<?php

/**
 * Per-order locks.
 */

declare(strict_types=1);

namespace Routable\ZenCart\Payments;

use Routable\ZenCart\Db\Database;
use Routable\ZenCart\Db\Schema;

/**
 * Atomic across PHP workers: one row per lock in `routable_locks`, inserted with INSERT IGNORE (the key lets one
 * caller in), its value the expiry time. A lock past its expiry (a crashed request) is taken over: only the expired
 * value read is deleted, so two takers can't both win.
 *
 * Two scopes: '' (paying the order, {@see PaymentProcessor}) and {@see self::STATUS} (marking it paid or failed,
 * {@see StatusSync}). They're separate rows, so a payment being made can still apply its own answer.
 */
final class OrderLock
{
    public const STATUS = 'status_';

    /** The browser's status check: held a few seconds and never released, so the API is asked at most that often. */
    public const POLL = 'poll_';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Takes the lock.
     */
    public function acquire(int $orderId, int $ttlSeconds = 60, string $scope = ''): bool
    {
        $name = self::name($orderId, $scope);
        if ($this->insert($name, time() + max(1, $ttlSeconds))) {
            return true;
        }

        $table = $this->db->table(Schema::LOCKS);
        $rows = $this->db->select('SELECT expires_at FROM ' . $table . ' WHERE lock_name = ?', [$name]);
        if ([] === $rows || (int) $rows[0]['expires_at'] >= time()) {
            return false;
        }
        $deleted = $this->db->execute('DELETE FROM ' . $table . ' WHERE lock_name = ? AND expires_at = ?', [$name, (int) $rows[0]['expires_at']]);

        return 1 === $deleted && $this->insert($name, time() + max(1, $ttlSeconds));
    }

    /**
     * Releases the lock (always in a `finally`).
     */
    public function release(int $orderId, string $scope = ''): void
    {
        $this->db->execute('DELETE FROM ' . $this->db->table(Schema::LOCKS) . ' WHERE lock_name = ?', [self::name($orderId, $scope)]);
    }

    private static function name(int $orderId, string $scope): string
    {
        return (in_array($scope, [self::STATUS, self::POLL], true) ? $scope : 'order_') . $orderId;
    }

    /**
     * @phpstan-impure
     */
    private function insert(string $name, int $expiry): bool
    {
        return $this->db->insertIgnore(Schema::LOCKS, ['lock_name' => $name, 'expires_at' => $expiry]);
    }
}
