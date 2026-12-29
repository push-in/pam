<?php

declare(strict_types=1);

namespace Nimbus\Tests\Cache;

use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Cache\SharedTableCacheStore;
use Nimbus\Runtime\SharedTables;
use Pam\Shared\Table;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SharedTableCacheStore::class)]
final class SharedTableCacheStoreTest extends TestCase
{
    private string $log = '';

    private string|false $previousLog = false;

    private float $now = 1_000.0;

    protected function setUp(): void
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'nimbus-cache-log');
        $this->previousLog = ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        SharedTables::assume(null);
        ini_set('error_log', $this->previousLog === false ? '' : $this->previousLog);
        @unlink($this->log);
    }

    public function testWorkersShareValuesAndForget(): void
    {
        [$table, $claims] = self::tables(16);
        // Two workers open the same named tables.
        $first = $this->store($table, $claims);
        $second = $this->store($table, $claims);

        $first->put('product:1', ['name' => 'Lamp', 'price' => 1990], 60);
        $first->put('visits', 41);
        self::assertSame(['name' => 'Lamp', 'price' => 1990], $second->get('product:1'));
        self::assertSame(42, $second->increment('visits'));
        self::assertSame(40, $first->increment('visits', -2));

        $second->forget('product:1');
        self::assertNull($first->get('product:1'), 'A forget() in one worker is seen by the others.');

        $first->put('a', 'x');
        $second->flush();
        self::assertNull($first->get('a'));
        self::assertNull($first->get('visits'));
        self::assertSame(0, $table->count());
    }

    public function testValuesExpireOnRead(): void
    {
        $store = $this->store(...self::tables(16));
        $store->put('token', 'abc', 10);
        $store->put('forever', 'kept');

        $this->now += 9.9;
        self::assertSame('abc', $store->get('token'));
        $this->now += 0.1;
        self::assertNull($store->get('token'));
        self::assertSame('kept', $store->get('forever'));

        $store->put('gone', 'x', 0);
        self::assertNull($store->get('gone'), 'A ttl of zero forgets the key.');
    }

    public function testValuesAreSerializedWithoutRestoringObjects(): void
    {
        [$table, $claims] = self::tables(16);
        $store = $this->store($table, $claims);
        $store->put('false', false);
        $store->put('float', 1.5);
        $store->put('object', new \ArrayObject([1]));

        self::assertFalse($store->get('false'));
        self::assertSame(1.5, $store->get('float'));
        self::assertInstanceOf(\__PHP_Incomplete_Class::class, $store->get('object'));
        $allowed = new SharedTableCacheStore($table, 16, allowedClasses: [\ArrayObject::class], claims: $claims);
        self::assertEquals(new \ArrayObject([1]), $allowed->get('object'));
    }

    public function testAddStoresOnlyAMissingOrExpiredKey(): void
    {
        [$table, $claims] = self::tables(16);
        $first = $this->store($table, $claims);
        $second = $this->store($table, $claims);

        self::assertTrue($first->add('job:7', 'first', 10));
        self::assertFalse($second->add('job:7', 'second', 10));
        self::assertSame('first', $second->get('job:7'));

        $this->now += 10.0;
        self::assertTrue($second->add('job:7', 'second', 10), 'An expired key is free again.');
        self::assertFalse($first->add('job:7', 'third', 10));
        self::assertSame('second', $first->get('job:7'));

        $first->forget('job:7');
        self::assertTrue($first->add('job:7', 'fourth'), 'A forgotten key is free again at once.');
        self::assertFalse($second->add('missing', 'x', 0));
    }

    public function testOnlyOneOfTwoConcurrentAddsOfAMissingKeyWins(): void
    {
        [$table, $claims] = self::tables(16);
        $other = $this->store($table, $claims);
        $otherWon = null;
        // The second worker runs its whole add() between the first worker's read and its claim.
        $racing = new RacingTable($table, static function () use ($other, &$otherWon): void {
            $otherWon = $other->add('k', 'other', 30);
        });
        $first = new SharedTableCacheStore($racing, 16, claims: $claims, clock: fn (): float => $this->now);

        $firstWon = $first->add('k', 'first', 30);

        self::assertTrue($otherWon);
        self::assertFalse($firstWon, 'Both workers read the key as missing; only one claim wins.');
        self::assertSame('other', $first->get('k'));
    }

    public function testOnlyOneOfTwoConcurrentAddsOfAnExpiredKeyWins(): void
    {
        [$table, $claims] = self::tables(16);
        $setup = $this->store($table, $claims);
        $setup->put('k', 'old', 5);
        $this->now += 6.0;
        $other = $this->store($table, $claims);
        $otherWon = null;
        $racing = new RacingTable($claims, static function () use ($other, &$otherWon): void {
            $otherWon = $other->add('k', 'other', 30);
        });
        $first = new SharedTableCacheStore($table, 16, claims: $racing, clock: fn (): float => $this->now);

        $firstWon = $first->add('k', 'first', 30);

        self::assertTrue($otherWon);
        self::assertFalse($firstWon);
        self::assertSame('other', $first->get('k'));
    }

    public function testAClaimOfARewrittenEntryLoses(): void
    {
        [$table, $claims] = self::tables(16);
        $setup = $this->store($table, $claims);
        $setup->put('k', 'old', 5);
        $this->now += 6.0;
        // Another worker writes the key after this one read it as expired, before it claims it.
        $racing = new RacingTable($claims, static function () use ($setup): void {
            $setup->put('k', 'fresh', 30);
        });
        $store = new SharedTableCacheStore($table, 16, claims: $racing, clock: fn (): float => $this->now);

        self::assertFalse($store->add('k', 'mine', 30));
        self::assertSame('fresh', $store->get('k'));
    }

    public function testAnAbandonedClaimIsReleasedAfterTenSeconds(): void
    {
        [$table, $claims] = self::tables(16);
        // A worker died between the claim of a missing key and the write of its value.
        $table->incr('lock:report', 'creating');
        $first = $this->store($table, $claims);
        $second = $this->store($table, $claims);

        self::assertNull($first->get('lock:report'));
        self::assertFalse($first->add('lock:report', 'a', 30));
        $this->now += 9.0;
        self::assertFalse($second->add('lock:report', 'b', 30), 'The second worker starts its own count.');
        $this->now += 1.0;
        self::assertTrue($first->add('lock:report', 'a', 30));
        $this->now += 10.0;
        self::assertFalse($second->add('lock:report', 'b', 30), 'The released key belongs to the first worker.');
        self::assertSame('a', $second->get('lock:report'));
    }

    public function testIncrementCountsFromZeroAndRestartsAnExpiredCounter(): void
    {
        $store = $this->store(...self::tables(16));
        self::assertSame(3, $store->increment('hits', 3));
        self::assertSame(4, $store->increment('hits'));

        $store->put('word', 'text');
        self::assertSame(1, $store->increment('word'), 'A value that is not a counter counts from zero.');

        $store->put('window', 5, 10);
        $this->now += 10.0;
        self::assertSame(1, $store->increment('window'));
        self::assertSame(1, $store->get('window'), 'The restarted counter has no ttl.');
        $this->now += 3_600.0;
        self::assertSame(1, $store->get('window'));
    }

    public function testConcurrentIncrementsOfANewKeyKeepEveryCount(): void
    {
        [$table, $claims] = self::tables(16);
        $other = $this->store($table, $claims);
        $counted = [];
        // The second worker increments five times between the first worker's read and its increment.
        $racing = new RacingTable($table, static function () use ($other, &$counted): void {
            for ($i = 0; $i < 5; ++$i) {
                $counted[] = $other->increment('hits');
            }
        });
        $first = new SharedTableCacheStore($racing, 16, claims: $claims, clock: fn (): float => $this->now);

        self::assertSame(6, $first->increment('hits'));
        self::assertSame([1, 2, 3, 4, 5], $counted);
        self::assertSame(6, $other->get('hits'));
    }

    public function testIncrementsOfAKeyInTheMiddleOfAClaimKeepEveryCount(): void
    {
        [$table, $claims] = self::tables(16);
        // The row another worker's claim created, before it wrote anything.
        $table->set('hits', ['creating' => 1]);
        $other = $this->store($table, $claims);
        $counted = [];
        // The second worker counts three times right before the first one writes.
        $racing = new RacingTable($table, static function () use ($other, &$counted): void {
            $counted = [$other->increment('hits'), $other->increment('hits'), $other->increment('hits')];
        }, 'set');
        $first = new SharedTableCacheStore($racing, 16, claims: $claims, clock: fn (): float => $this->now);

        self::assertSame(4, $first->increment('hits'), 'No write replaces what the other worker counted.');
        self::assertSame([1, 2, 3], $counted);
        self::assertSame(4, $other->get('hits'));
        self::assertFalse($other->add('hits', 'x'), 'The counter is a live key.');
    }

    public function testConcurrentRestartsOfAValueThatIsNotACounterKeepEveryCount(): void
    {
        [$table, $claims] = self::tables(16);
        $this->store($table, $claims)->put('k', 'text');
        $other = $this->store($table, $claims);
        $counted = [];
        // The second worker restarts the counter and counts twice while the first one claims it.
        $racing = new RacingTable($claims, static function () use ($other, &$counted): void {
            $counted = [$other->increment('k'), $other->increment('k')];
        });
        $first = new SharedTableCacheStore($table, 16, claims: $racing, clock: fn (): float => $this->now);

        self::assertSame(3, $first->increment('k'), 'The claim lost, so the first worker counts on the restarted counter.');
        self::assertSame([1, 2], $counted);
        self::assertSame(3, $other->get('k'));
    }

    public function testConcurrentRestartsOfAnExpiredCounterKeepEveryCount(): void
    {
        [$table, $claims] = self::tables(16);
        $this->store($table, $claims)->put('window', 5, 10);
        $this->now += 10.0;
        $other = $this->store($table, $claims);
        $counted = [];
        $racing = new RacingTable($claims, static function () use ($other, &$counted): void {
            $counted = [$other->increment('window'), $other->increment('window')];
        });
        $first = new SharedTableCacheStore($table, 16, claims: $racing, clock: fn (): float => $this->now);

        self::assertSame(3, $first->increment('window'));
        self::assertSame([1, 2], $counted);
        $this->now += 3_600.0;
        self::assertSame(3, $other->get('window'), 'The restarted counter has no ttl.');
    }

    public function testRepositoryWindowsCountAcrossWorkers(): void
    {
        [$table, $claims] = self::tables(16);
        $first = new Repository($this->store($table, $claims));
        $second = new Repository($this->store($table, $claims));

        self::assertSame(1, $first->incrementWindow('login:ip', 1, 60));
        self::assertSame(2, $second->incrementWindow('login:ip', 1, 60));
        $this->now += 60.0;
        self::assertSame(1, $second->incrementWindow('login:ip', 1, 60));
    }

    public function testConcurrentWindowsOfANewKeyKeepEveryCount(): void
    {
        [$table, $claims] = self::tables(16);
        $other = new Repository($this->store($table, $claims));
        $counted = [];
        // The second worker opens the window and counts twice right before the first one writes.
        $racing = new RacingTable($table, static function () use ($other, &$counted): void {
            $counted = [$other->incrementWindow('login:ip', 1, 60), $other->incrementWindow('login:ip', 1, 60)];
        }, 'set');
        $first = new Repository(new SharedTableCacheStore($racing, 16, claims: $claims, clock: fn (): float => $this->now));

        self::assertSame(3, $first->incrementWindow('login:ip', 1, 60), 'No write replaces what the other worker counted.');
        self::assertSame([1, 2], $counted);
        self::assertSame(3, $other->get('login:ip'));
        $this->now += 59.0;
        self::assertSame(4, $other->incrementWindow('login:ip', 1, 60), 'Later increments never extend the window.');
        $this->now += 1.0;
        self::assertSame(1, $other->incrementWindow('login:ip', 1, 60));
    }

    public function testAValueLargerThanTheColumnIsNotStoredNorTruncated(): void
    {
        $store = new SharedTableCacheStore(...[...self::named(16), 'valueBytes' => 32, 'clock' => fn (): float => $this->now]);
        $store->put('page', 'old');
        $store->put('page', str_repeat('x', 100));

        self::assertNull($store->get('page'), 'The old value is forgotten, not served.');
        self::assertFalse($store->add('page', str_repeat('x', 100)));
        self::assertNull($store->get('page'));
        $store->put('other', str_repeat('y', 100));
        self::assertSame(1, substr_count($this->logged(), 'does not fit the 32-byte column'), 'One warning per minute.');
        self::assertStringContainsString('for [page]', $this->logged());
        $store->put('fits', str_repeat('z', 24));
        self::assertSame(str_repeat('z', 24), $store->get('fits'));
    }

    public function testAFullTableDropsExpiredEntriesThenTheOldest(): void
    {
        [$table, $claims] = self::tables(4);
        $store = $this->store($table, $claims, 4);
        $store->put('a', 1, 5);
        $this->now += 0.001;
        $store->put('b', 2);
        $this->now += 0.001;
        $store->put('c', 3);
        $this->now += 0.001;
        $store->put('d', 4);
        $this->now += 6.0;

        $store->put('e', 5);
        self::assertSame([null, 2, 3, 4, 5], array_map($store->get(...), ['a', 'b', 'c', 'd', 'e']), 'The expired a made room.');
        self::assertSame('', $this->logged());

        $store->put('f', 6);
        self::assertNull($store->get('b'), 'b, the oldest live entry, was dropped.');
        self::assertSame([3, 4, 5, 6], array_map($store->get(...), ['c', 'd', 'e', 'f']));
        self::assertStringContainsString('the shared table is full (4 rows), so 1 live entries were dropped', $this->logged());
    }

    public function testLongKeysAreHashedToTheTableKeySize(): void
    {
        [$table, $claims] = self::tables(16);
        $store = $this->store($table, $claims);
        $long = 'tag:' . str_repeat('k', 200);
        $store->put($long, 'v');
        $store->put('#a', 'hash-like');

        self::assertSame('v', $store->get($long));
        self::assertNull($store->get('tag:' . str_repeat('k', 199)));
        self::assertSame('hash-like', $store->get('#a'));
        foreach ($table as $key => $row) {
            self::assertLessThanOrEqual(48, strlen((string) $key));
        }
    }

    public function testFallsBackToAMemoryStoreWithoutSharedTables(): void
    {
        SharedTables::assume(false);
        self::assertInstanceOf(MemoryStore::class, SharedTableCacheStore::orMemoryStore());
        self::assertStringContainsString('has no PAM shared tables', $this->logged());

        SharedTables::assume(true);
        self::assertInstanceOf(SharedTableCacheStore::class, SharedTableCacheStore::orMemoryStore(rows: 16));
    }

    public function testInvalidConfigurationIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SharedTableCacheStore(rows: 16, valueBytes: 0, name: 'invalid');
    }

    private function store(Table $table, Table $claims, int $rows = 16): SharedTableCacheStore
    {
        return new SharedTableCacheStore($table, $rows, claims: $claims, clock: fn (): float => $this->now);
    }

    /**
     * Tables under a name of their own: the same tests run on the stand-in of tests/runtime.php
     * and on the runtime's shared memory (`pam vendor/bin/phpunit`).
     *
     * @return array{Table, Table}
     */
    private static function tables(int $rows): array
    {
        $named = self::named($rows);
        $store = new SharedTableCacheStore(rows: $rows, name: $named['name']);
        $property = new \ReflectionProperty($store, 'table');
        $claims = new \ReflectionProperty($store, 'claims');
        $table = $property->getValue($store);
        $claimTable = $claims->getValue($store);
        self::assertInstanceOf(Table::class, $table);
        self::assertInstanceOf(Table::class, $claimTable);
        return [$table, $claimTable];
    }

    /** @return array{rows: int, name: string} */
    private static function named(int $rows): array
    {
        return ['rows' => $rows, 'name' => 'cache_' . bin2hex(random_bytes(6))];
    }

    private function logged(): string
    {
        clearstatcache(true, $this->log);
        return (string) file_get_contents($this->log);
    }
}

/**
 * A table that runs another worker's step right before its first increment (the moment
 * between a worker's read and its claim), or before its first write.
 */
final class RacingTable extends Table
{
    private bool $raced = false;

    /**
     * @param \Closure(): void $race
     * @param 'incr'|'set' $before
     */
    public function __construct(
        private readonly Table $inner,
        private readonly \Closure $race,
        private readonly string $before = 'incr',
    ) {
        parent::__construct(1);
    }

    public function set(string $key, array $values): bool
    {
        $this->race('set');
        return $this->inner->set($key, $values);
    }

    public function get(string $key, ?string $field = null): array|int|float|string|false
    {
        return $this->inner->get($key, $field);
    }

    public function del(string $key): bool
    {
        return $this->inner->del($key);
    }

    public function incr(string $key, string $column, int|float $incrby = 1): int|float|false
    {
        $this->race('incr');
        return $this->inner->incr($key, $column, $incrby);
    }

    private function race(string $operation): void
    {
        if (!$this->raced && $operation === $this->before) {
            $this->raced = true;
            ($this->race)();
        }
    }

    public function count(): int
    {
        return $this->inner->count();
    }
}
