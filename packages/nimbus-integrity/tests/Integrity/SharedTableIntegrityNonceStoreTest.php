<?php

declare(strict_types=1);

namespace Nimbus\Tests\Integrity;

use Nimbus\Integrity\IntegrityNonces;
use Nimbus\Integrity\SharedTableIntegrityNonceStore;
use Pam\Shared\Table;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SharedTableIntegrityNonceStore::class)]
final class SharedTableIntegrityNonceStoreTest extends TestCase
{
    private int $now = 1_800_000_000;

    public function testANonceIssuedOnOneWorkerIsSpentOnceOnAnother(): void
    {
        $table = self::table(16);
        // Two workers of one server open the same named table.
        $first = $this->nonces($table, 16);
        $second = $this->nonces($table, 16);

        $nonce = $first->issue('payment', 'session:1');

        self::assertFalse($second->consume($nonce, 'login', 'session:1'), 'another purpose');
        self::assertFalse($second->consume($nonce, 'payment', 'session:2'), 'another binding');
        self::assertTrue($second->consume($nonce, 'payment', 'session:1'));
        self::assertFalse($first->consume($nonce, 'payment', 'session:1'), 'spent on the other worker');
        self::assertFalse($second->consume($nonce, 'payment', 'session:1'));
        self::assertSame(0, $table->count(), 'a spent nonce leaves the table');
    }

    public function testOnlyOneOfTwoRacingWorkersSpendsANonce(): void
    {
        $table = self::table(16);
        $store = new SharedTableIntegrityNonceStore($table, 16, clock: fn (): int => $this->now);
        $nonce = $this->nonces($table, 16)->issue('payment');
        $key = hash('sha256', $nonce);

        // Both workers read the row before either spends it: the delete decides.
        self::assertNotNull($store->find($key));
        self::assertNotNull($store->find($key));
        self::assertTrue($store->spend($key, 300));
        self::assertFalse($store->spend($key, 300));
    }

    public function testExpiredNoncesAreRefusedAndMakeRoomWhenTheTableIsFull(): void
    {
        $table = self::table(2);
        $nonces = $this->nonces($table, 2);
        $old = $nonces->issue('payment');
        $nonces->issue('payment');

        $this->now += 300;
        self::assertFalse($nonces->consume($old, 'payment'), 'expired');
        $fresh = $nonces->issue('payment');

        self::assertSame(1, $table->count(), 'the two expired rows made room for the new one');
        self::assertTrue($nonces->consume($fresh, 'payment'));
    }

    public function testATableFullOfLiveNoncesRefusesToIssueAnother(): void
    {
        $table = self::table(2);
        $nonces = $this->nonces($table, 2);
        $first = $nonces->issue('payment');
        $nonces->issue('payment');

        try {
            $nonces->issue('payment');
            self::fail('A full table issued a nonce it could not keep.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('full', $exception->getMessage());
        }
        self::assertTrue($nonces->consume($first, 'payment'), 'no live nonce was dropped');
    }

    public function testTheTableHoldsNoUsableNonce(): void
    {
        $table = self::table(4);
        $nonce = $this->nonces($table, 4)->issue('payment', 'session:1');

        $dump = serialize(iterator_to_array($table));
        self::assertStringNotContainsString($nonce, $dump);
        self::assertStringNotContainsString('session:1', $dump);
        self::assertStringNotContainsString('payment', $dump);
    }

    public function testTheTableNeedsARow(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SharedTableIntegrityNonceStore(self::table(1), 0);
    }

    private function nonces(Table $table, int $rows): IntegrityNonces
    {
        $clock = fn (): int => $this->now;
        return new IntegrityNonces(new SharedTableIntegrityNonceStore($table, $rows, clock: $clock), 300, $clock);
    }

    private static function table(int $rows): Table
    {
        $table = new Table($rows, 0.2, 'nonces_' . bin2hex(random_bytes(6)), 64);
        $table->column('purpose', Table::TYPE_STRING, 64);
        $table->column('binding', Table::TYPE_STRING, 64);
        $table->column('expires', Table::TYPE_INT);
        $table->create();
        return $table;
    }
}
