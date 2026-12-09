<?php

declare(strict_types=1);

namespace Nimbus\Tests\RateLimit;

use Nimbus\RateLimit\SharedTableRateLimitStore;
use Pam\Shared\Table;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SharedTableRateLimitStore::class)]
final class SharedTableRateLimitStoreTest extends TestCase
{
    private string $log = '';

    private string|false $previousLog = false;

    protected function setUp(): void
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'nimbus-rate-limit-log');
        $this->previousLog = ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousLog === false ? '' : $this->previousLog);
        @unlink($this->log);
    }

    public function testWorkersSpendTheSameBucket(): void
    {
        $table = self::table(16);
        // Two workers open the same named table.
        $first = new SharedTableRateLimitStore($table, 16);
        $second = new SharedTableRateLimitStore($table, 16);

        self::assertTrue($first->consume('auth:1.2.3.4', 1, 2, 100.0)->allowed);
        self::assertTrue($second->consume('auth:1.2.3.4', 1, 2, 100.0)->allowed);
        $refused = $first->consume('auth:1.2.3.4', 1, 2, 100.0);
        self::assertFalse($refused->allowed);
        self::assertSame(1, $refused->retryAfterSeconds);
        self::assertTrue($second->consume('auth:1.2.3.4', 1, 2, 101.0)->allowed, 'Tokens refill over time.');
        self::assertTrue($second->consume('auth:5.6.7.8', 1, 2, 101.0)->allowed, 'Keys are independent.');
    }

    public function testAFullTableDropsTheLeastRecentlyUsedBucketForANewClient(): void
    {
        $table = self::table(2);
        $store = new SharedTableRateLimitStore($table, 2);
        self::assertSame(4, $store->consume('a', 1, 5, 100.000)->remaining);
        self::assertSame(4, $store->consume('b', 1, 5, 100.001)->remaining);
        self::assertSame(3, $store->consume('a', 1, 5, 100.002)->remaining, 'a is now the most recently used.');

        $new = $store->consume('c', 1, 5, 100.003);

        self::assertTrue($new->allowed, 'A full table admits a new client.');
        self::assertSame(2, $store->consume('a', 1, 5, 100.004)->remaining, 'a kept its bucket.');
        self::assertSame(4, $store->consume('b', 1, 5, 100.005)->remaining, 'b, the least recently used, was dropped.');
        self::assertSame(2, $table->count());
    }

    public function testEachPassFreesABatchAndIdleBucketsGoFirst(): void
    {
        // 128 rows: a pass frees at least 128 / 64 = 2 of them.
        $table = self::table(128);
        $store = new SharedTableRateLimitStore($table, 128, idleTtlSeconds: 10.0);
        for ($i = 0; $i < 128; ++$i) {
            $store->consume("k{$i}", 1, 5, 100.0 + $i / 1_000);
        }

        $store->consume('x', 1, 5, 100.2);
        self::assertSame(127, $table->count(), 'k0 and k1 made room for x.');
        $store->consume('y', 1, 5, 100.2);
        self::assertSame(128, $table->count(), 'y fit without a pass.');
        $store->consume('z', 1, 5, 100.2);
        self::assertSame(127, $table->count());
        foreach (['k0', 'k1', 'k2', 'k3'] as $dropped) {
            self::assertFalse($table->get($dropped), "{$dropped} was dropped.");
        }
        self::assertIsArray($table->get('k4'));

        $store->consume('v', 1, 5, 100.2);
        // k4 to k49 (100.004 to 100.049) have been idle for 10 seconds: they all go, and nothing in use does.
        self::assertTrue($store->consume('w', 1, 5, 110.0495)->allowed);
        self::assertSame(128 - 46 + 1, $table->count());
        self::assertFalse($table->get('k49'));
        self::assertIsArray($table->get('k50'));
    }

    public function testDroppingIdleBucketsIsSilentAndDroppingBucketsInUseWarnsOncePerMinute(): void
    {
        $store = new SharedTableRateLimitStore(self::table(2), 2, idleTtlSeconds: 10.0);
        $store->consume('auth:192.0.2.1', 1, 5, 100.0);
        $store->consume('auth:192.0.2.2', 1, 5, 100.0);
        self::assertTrue($store->consume('auth:192.0.2.3', 1, 5, 111.0)->allowed);
        self::assertSame('', $this->logged(), 'Idle buckets go without a warning.');

        $store->consume('auth:192.0.2.4', 1, 5, 111.0);
        self::assertTrue($store->consume('auth:192.0.2.5', 1, 5, 112.0)->allowed);
        self::assertTrue($store->consume('auth:192.0.2.6', 1, 5, 113.0)->allowed);
        self::assertSame(1, substr_count($this->logged(), 'SharedTableRateLimitStore'), 'One warning a minute.');

        $store->consume('auth:192.0.2.7', 1, 5, 171.0);
        $store->consume('auth:192.0.2.8', 1, 5, 171.0);
        self::assertTrue($store->consume('auth:192.0.2.9', 1, 5, 172.0)->allowed);
        self::assertSame(2, substr_count($this->logged(), 'SharedTableRateLimitStore'));
        self::assertStringContainsString('the shared table is full (2 rows), so 1 buckets still in use were dropped', $this->logged());
        self::assertStringNotContainsString('192.0.2', $this->logged(), 'The log never names a client.');
    }

    public function testLongKeysFitTheTable(): void
    {
        $store = new SharedTableRateLimitStore(self::table(4), 4);
        $key = str_repeat('k', 300);
        self::assertTrue($store->consume($key, 1, 1, 1.0)->allowed);
        self::assertFalse($store->consume($key, 1, 1, 1.0)->allowed);
    }

    /**
     * A table with the store's columns, under a name of its own: the same tests run on the
     * stand-in of tests/runtime.php and on the runtime's shared memory (`pam vendor/bin/phpunit`).
     */
    private static function table(int $rows): Table
    {
        $table = new Table($rows, 0.2, 'limits_' . bin2hex(random_bytes(6)));
        $table->column('tokens', Table::TYPE_FLOAT);
        $table->column('updated_at', Table::TYPE_FLOAT);
        $table->create();
        return $table;
    }

    private function logged(): string
    {
        clearstatcache(true, $this->log);
        return (string) file_get_contents($this->log);
    }
}
