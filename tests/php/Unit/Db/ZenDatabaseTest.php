<?php

declare(strict_types=1);

namespace Routable\ZenCart\Tests\Unit\Db;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\ZenCart\Db\ZenDatabase;
use Routable\ZenCart\Tests\Fakes\FakeQueryFactory;

final class ZenDatabaseTest extends TestCase
{
    private FakeQueryFactory $zc;
    private ZenDatabase $db;

    protected function setUp(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE zen_things (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, n INT NULL)');
        $this->zc = new FakeQueryFactory($pdo);
        $this->db = new ZenDatabase($this->zc, 'zen_');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function awkwardText(): iterable
    {
        yield 'a quote' => ["O'Brien"];
        yield 'a question mark' => ['what?'];
        yield 'an injection' => ["x'); DROP TABLE zen_things; --"];
        yield 'unicode' => ['Zoë 中文'];
    }

    #[DataProvider('awkwardText')]
    public function testValuesAreBoundSafely(string $text): void
    {
        $this->db->execute('INSERT INTO ' . $this->db->table('things') . ' (name, n) VALUES (?, ?)', [$text, null]);

        $this->assertSame([['name' => $text, 'n' => null]], $this->db->select('SELECT name, n FROM zen_things WHERE name = ?', [$text]));
    }

    public function testTypesAreWrittenAsThemselves(): void
    {
        $this->db->execute('INSERT INTO zen_things (name, n) VALUES (?, ?)', ['a', 7]);
        $this->db->execute('INSERT INTO zen_things (name, n) VALUES (?, ?)', ['b', true]);

        $this->assertStringContainsString("VALUES ('a', 7)", $this->zc->queries[0]);
        $this->assertStringContainsString("VALUES ('b', 1)", $this->zc->queries[1]);
        $this->assertSame(2, $this->db->lastInsertId());
    }

    public function testTooFewOrTooManyValuesIsADeveloperError(): void
    {
        $this->expectException(\LogicException::class);
        $this->db->select('SELECT * FROM zen_things WHERE id = ? AND name = ?', [1]);
    }

    public function testCountsChangedRows(): void
    {
        $this->db->execute("INSERT INTO zen_things (name) VALUES ('a'), ('b')");

        $this->assertSame(2, $this->db->execute('UPDATE zen_things SET n = ?', [3]));
    }

    public function testInsertIgnoreLetsOneIn(): void
    {
        $this->zc->pdo->exec('CREATE TABLE zen_locks (lock_name TEXT PRIMARY KEY, expires_at INT)');

        $this->assertTrue($this->db->insertIgnore('locks', ['lock_name' => 'a', 'expires_at' => 1]));
        $this->assertFalse($this->db->insertIgnore('locks', ['lock_name' => 'a', 'expires_at' => 2]));
        $this->assertStringStartsWith('INSERT IGNORE INTO zen_locks (lock_name, expires_at)', $this->zc->queries[0]);
    }

    public function testTheFakeAnswersARepeatedSelectFromMemoryAsZenCartDoes(): void
    {
        $this->zc->Execute('SELECT name FROM zen_things');
        $this->zc->Execute("INSERT INTO zen_things (name) VALUES ('a')");

        $this->assertSame([], iterator_to_array($this->zc->Execute('SELECT name FROM zen_things')), 'remembered');
        $this->assertSame([['name' => 'a']], iterator_to_array($this->zc->Execute('SELECT name FROM zen_things', null, false, 0, true)), 'asked fresh');
    }

    /**
     * @return iterable<string, array{string, list<array{name: string}>}>
     */
    public static function writes(): iterable
    {
        yield 'a row added' => ["INSERT INTO zen_things (name) VALUES ('b')", [['name' => 'a'], ['name' => 'b']]];
        yield 'a row changed' => ["UPDATE zen_things SET name = 'c'", [['name' => 'c']]];
        yield 'a row removed' => ['DELETE FROM zen_things', []];
    }

    /**
     * @param list<array{name: string}> $want
     */
    #[DataProvider('writes')]
    public function testAReadAfterAWriteInTheSameRequestSeesIt(string $write, array $want): void
    {
        $this->db->execute("INSERT INTO zen_things (name) VALUES ('a')");
        $read = fn (): array => $this->db->select('SELECT name FROM zen_things WHERE id > ? ORDER BY id', [0]);
        $this->assertSame([['name' => 'a']], $read());

        $this->db->execute($write);

        $this->assertSame($want, $read());
    }
}
