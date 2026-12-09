<?php

declare(strict_types=1);

namespace Nimbus\Tests\Cache;

use Nimbus\Cache\Repository;
use Nimbus\Redis\RedisCacheStore;
use Nimbus\Redis\RedisLock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RedisLock::class)]
final class RedisCacheLockTest extends TestCase
{
    /** @return iterable<string, array{Repository}> */
    public static function repositories(): iterable
    {
        yield 'redis' => [new Repository(new RedisCacheStore(new FakeRedis()))];
    }

    #[DataProvider('repositories')]
    public function testOnlyOneOwnerHoldsTheLock(Repository $cache): void
    {
        $first = $cache->lock('ask:7', 30);
        $second = $cache->lock('ask:7', 30);

        self::assertTrue($first->get());
        self::assertFalse($second->get());
        self::assertTrue($first->isOwnedByCurrentProcess());
        self::assertFalse($second->isOwnedByCurrentProcess());
        self::assertFalse($second->release());
        self::assertTrue($first->release());
        self::assertTrue($second->get());
        $second->forceRelease();
        self::assertTrue($cache->lock('ask:7')->get());
    }

    #[DataProvider('repositories')]
    public function testGetRunsTheCallbackUnderTheLockAndReleasesIt(Repository $cache): void
    {
        $result = $cache->lock('report', 10)->get(static function () use ($cache): string {
            self::assertFalse($cache->lock('report')->get(), 'Held while the callback runs.');
            return 'done';
        });

        self::assertSame('done', $result);
        self::assertTrue($cache->lock('report')->get());
        self::assertFalse($cache->lock('report')->get(static fn (): string => 'never'));
    }

    #[DataProvider('repositories')]
    public function testOwnersRestoreTheLockInAnotherProcess(Repository $cache): void
    {
        $lock = $cache->lock('job', 60);
        self::assertTrue($lock->get());

        $restored = $cache->restoreLock('job', $lock->owner());

        self::assertTrue($restored->isOwnedByCurrentProcess());
        self::assertTrue($restored->release());
        self::assertTrue($cache->lock('job')->get());
    }
}
