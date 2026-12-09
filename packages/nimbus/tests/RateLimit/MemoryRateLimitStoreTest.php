<?php

declare(strict_types=1);

namespace Nimbus\Tests\RateLimit;

use Nimbus\RateLimit\MemoryRateLimitStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MemoryRateLimitStore::class)]
final class MemoryRateLimitStoreTest extends TestCase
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

    public function testTokenBucketIsDeterministicAndRefills(): void
    {
        $store = new MemoryRateLimitStore();

        self::assertTrue($store->consume('user:1', 2, 2, 100.0)->allowed);
        self::assertTrue($store->consume('user:1', 2, 2, 100.0)->allowed);
        $limited = $store->consume('user:1', 2, 2, 100.0);
        self::assertFalse($limited->allowed);
        self::assertSame(1, $limited->retryAfterSeconds);

        self::assertTrue($store->consume('user:1', 2, 2, 100.5)->allowed);
    }

    public function testAFullStoreDropsTheLeastRecentlyUsedBucketForANewClient(): void
    {
        $store = new MemoryRateLimitStore(maxBuckets: 2, idleTtlSeconds: 300.0);
        self::assertSame(4, $store->consume('a', 1, 5, 100.0)->remaining);
        self::assertSame(4, $store->consume('b', 1, 5, 100.0)->remaining);
        self::assertSame(3, $store->consume('a', 1, 5, 100.0)->remaining, 'a is now the most recently used.');

        $new = $store->consume('c', 1, 5, 100.0);

        self::assertTrue($new->allowed, 'A full store admits a new client.');
        self::assertSame(2, $store->consume('a', 1, 5, 100.0)->remaining, 'a kept its bucket.');
        self::assertSame(4, $store->consume('b', 1, 5, 100.0)->remaining, 'b, the least recently used, was dropped.');
    }

    public function testEachPassFreesABatchOfTheLeastRecentlyUsedBuckets(): void
    {
        // 128 buckets: a pass frees 128 / 64 = 2 of them.
        $store = new MemoryRateLimitStore(maxBuckets: 128);
        for ($i = 0; $i < 128; ++$i) {
            $store->consume("k{$i}", 1, 5, 100.0);
        }

        self::assertTrue($store->consume('new', 1, 5, 100.0)->allowed);
        for ($i = 2; $i < 128; ++$i) {
            self::assertSame(3, $store->consume("k{$i}", 1, 5, 100.0)->remaining, "k{$i} kept its bucket.");
        }
        self::assertSame(4, $store->consume('k0', 1, 5, 100.0)->remaining, 'k0 was dropped; it fits without a pass.');
        self::assertSame(4, $store->consume('k1', 1, 5, 100.0)->remaining, 'k1 was dropped.');
        self::assertSame(2, $store->consume('k3', 1, 5, 100.0)->remaining, 'k3 kept its bucket: new and k2 made room for k1.');
        self::assertSame(4, $store->consume('k2', 1, 5, 100.0)->remaining, 'k2 was dropped.');
    }

    public function testANewClientGetsABucketWhileAFloodFillsTheStore(): void
    {
        $store = new MemoryRateLimitStore();
        // 65,536 addresses within 66 seconds fill the default store with buckets in use.
        for ($i = 0; $i < 65_536; ++$i) {
            $store->consume('auth:flood-' . $i, 1, 10, 1_000.0 + $i / 1_000);
        }

        self::assertTrue($store->consume('auth:203.0.113.9', 1, 10, 1_066.0)->allowed);
        for ($i = 65_536; $i < 70_000; ++$i) {
            $store->consume('auth:flood-' . $i, 1, 10, 1_066.0);
        }
        self::assertSame(8, $store->consume('auth:203.0.113.9', 1, 10, 1_066.0)->remaining, 'The flood drops the oldest buckets first.');
    }

    public function testDroppingIdleBucketsIsSilentAndDroppingBucketsInUseWarnsOncePerMinute(): void
    {
        $store = new MemoryRateLimitStore(maxBuckets: 2, idleTtlSeconds: 10.0);
        $store->consume('auth:192.0.2.1', 1, 5, 100.0);
        $store->consume('auth:192.0.2.2', 1, 5, 100.0);
        self::assertTrue($store->consume('auth:192.0.2.3', 1, 5, 111.0)->allowed);
        self::assertSame('', $this->logged(), 'Idle buckets go without a warning.');

        $store->consume('auth:192.0.2.4', 1, 5, 111.0);
        self::assertTrue($store->consume('auth:192.0.2.5', 1, 5, 112.0)->allowed);
        self::assertTrue($store->consume('auth:192.0.2.6', 1, 5, 113.0)->allowed);
        self::assertSame(1, substr_count($this->logged(), 'MemoryRateLimitStore'), 'One warning a minute.');

        $store->consume('auth:192.0.2.7', 1, 5, 171.0);
        $store->consume('auth:192.0.2.8', 1, 5, 171.0);
        self::assertTrue($store->consume('auth:192.0.2.9', 1, 5, 172.0)->allowed);
        self::assertSame(2, substr_count($this->logged(), 'MemoryRateLimitStore'));
        self::assertStringContainsString('the store is full (2 buckets), so 1 buckets still in use were dropped', $this->logged());
        self::assertStringNotContainsString('192.0.2', $this->logged(), 'The log never names a client.');
    }

    private function logged(): string
    {
        clearstatcache(true, $this->log);
        return (string) file_get_contents($this->log);
    }
}
