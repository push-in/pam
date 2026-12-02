<?php

declare(strict_types=1);

namespace Nimbus\Tests\Session;

use Nimbus\Redis\RedisSessionStore;
use Nimbus\Session\Session;
use Nimbus\Tests\Redis\SocketConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RedisSessionStore::class)]
final class RedisSessionStoreTest extends TestCase
{
    public function testRedisStore(): void
    {
        $host = getenv('NIMBUS_TEST_REDIS');
        if (!is_string($host) || $host === '') {
            self::markTestSkipped('Set NIMBUS_TEST_REDIS=host:port to run against Redis.');
        }
        $redis = new SocketConnection($host);
        $store = new RedisSessionStore($redis, 'nimbus-test:session:');
        $id = Session::newId();
        self::assertNull($store->read($id));
        $store->write($id, ['user' => 7, 'list' => [1, 2]], 60);
        self::assertSame(['user' => 7, 'list' => [1, 2]], $store->read($id));
        $ttl = $redis->command(['TTL', 'nimbus-test:session:' . $id]);
        self::assertIsInt($ttl);
        self::assertGreaterThan(55, $ttl);
        $store->destroy($id);
        self::assertNull($store->read($id));
        self::assertSame(0, $store->gc());
    }
}
