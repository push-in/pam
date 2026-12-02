<?php

declare(strict_types=1);

namespace Nimbus\Tests\Scheduling;

use Nimbus\Scheduling\RedisSchedulerLock;
use Nimbus\Tests\Redis\SocketConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RedisSchedulerLock::class)]
final class RedisSchedulerLockTest extends TestCase
{
    public function testTheRedisLockIsSharedAndOwned(): void
    {
        $host = getenv('NIMBUS_TEST_REDIS');
        if (!is_string($host) || $host === '') {
            self::markTestSkipped('Set NIMBUS_TEST_REDIS=host:port to run against Redis.');
        }
        $prefix = 'nimbus:test:' . bin2hex(random_bytes(6)) . ':';
        $first = new RedisSchedulerLock(new SocketConnection($host), $prefix);
        $second = new RedisSchedulerLock(new SocketConnection($host), $prefix);

        self::assertTrue($first->acquire('report', 60));
        self::assertFalse($second->acquire('report', 60));
        $second->release('report');
        self::assertFalse($second->acquire('report', 60));
        $first->release('report');
        self::assertTrue($second->acquire('report', 60));
        $second->release('report');
    }
}
