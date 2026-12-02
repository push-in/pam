<?php

declare(strict_types=1);

namespace Nimbus\Tests\Auth;

use Nimbus\Redis\RedisTokenRevocationStore;
use Nimbus\Tests\Redis\SocketConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RedisTokenRevocationStore::class)]
final class RedisTokenRevocationStoreTest extends TestCase
{
    public function testRevocationsAreSharedThroughARealServer(): void
    {
        $host = getenv('NIMBUS_TEST_REDIS');
        if (!is_string($host) || $host === '') {
            self::markTestSkipped('Set NIMBUS_TEST_REDIS=host:port to run against Redis.');
        }
        $redis = new SocketConnection($host);
        $revocations = new RedisTokenRevocationStore($redis, 'nimbus-test:revoked:');
        $revocations->revoke('jti-redis', time() + 60);
        self::assertTrue((new RedisTokenRevocationStore(new SocketConnection($host), 'nimbus-test:revoked:'))->isRevoked('jti-redis', time()));
        self::assertFalse($revocations->isRevoked('jti-other', time()));
        $redis->command(['DEL', 'nimbus-test:revoked:jti-redis']);
    }
}
