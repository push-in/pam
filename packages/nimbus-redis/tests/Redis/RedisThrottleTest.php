<?php

declare(strict_types=1);

namespace Nimbus\Tests\Redis;

use Nimbus\App;
use Nimbus\Cache\Repository;
use Nimbus\RateLimit\RateLimiter;
use Nimbus\Redis\Connection;
use Nimbus\Redis\RedisCacheStore;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** Opt-in: `NIMBUS_TEST_REDIS=host:port`. */
#[CoversClass(RedisCacheStore::class)]
final class RedisThrottleTest extends TestCase
{
    public function testAWindowCounterGetsItsLifetimeOnceAndIsNeverExtended(): void
    {
        $redis = $this->redisOrSkip();
        $redis->command(['DEL', 'nimbus:test:window:hits', 'nimbus:test:window:bare']);
        $store = new RedisCacheStore($redis, 'nimbus:test:window:');

        self::assertSame(1, $store->incrementWindow('hits', 1, 30));
        $ttl = $redis->command(['TTL', 'nimbus:test:window:hits']);
        self::assertTrue(is_int($ttl) && $ttl > 0 && $ttl <= 30, 'the first hit starts the window');
        $redis->command(['EXPIRE', 'nimbus:test:window:hits', 5]);
        self::assertSame(3, $store->incrementWindow('hits', 2, 30));
        $ttl = $redis->command(['TTL', 'nimbus:test:window:hits']);
        self::assertTrue(is_int($ttl) && $ttl > 0 && $ttl <= 5, 'a later hit keeps the window it found');

        $redis->command(['SET', 'nimbus:test:window:bare', 4]);
        self::assertSame(5, $store->incrementWindow('bare', 1, 30));
        $ttl = $redis->command(['TTL', 'nimbus:test:window:bare']);
        self::assertTrue(is_int($ttl) && $ttl > 0, 'a counter left without a lifetime gets one');
    }

    public function testAThrottledBurstThroughRedisRunsTheHandlerUpToTheLimit(): void
    {
        $redis = $this->redisOrSkip();
        $keys = $redis->command(['KEYS', 'nimbus:test:throttle:*']);
        if (is_array($keys) && $keys !== []) {
            $redis->command(['DEL', ...$keys]);
        }
        $app = new App(discoverPackages: false);
        $app->container()->instance(
            RateLimiter::class,
            new RateLimiter(new Repository(new RedisCacheStore(new YieldingConnection($redis), 'nimbus:test:throttle:'))),
        );
        $runs = 0;
        $app->post('/login', static function () use (&$runs): array {
            ++$runs;
            return ['ok' => true];
        })->throttle(3, 1);

        $fibers = [];
        for ($index = 0; $index < 30; ++$index) {
            $fiber = new \Fiber(static fn (): Response => $app->handle(new Request('POST', '/login', [], [], '{}'), new Response()));
            $fiber->start();
            $fibers[] = $fiber;
        }
        do {
            $running = false;
            foreach ($fibers as $fiber) {
                if ($fiber->isSuspended()) {
                    $fiber->resume();
                    $running = true;
                }
            }
        } while ($running);
        $statuses = array_map(static function (\Fiber $fiber): int {
            $response = $fiber->getReturn();
            return $response instanceof Response ? $response->export()['status'] : 0;
        }, $fibers);

        self::assertSame(3, $runs);
        self::assertSame([200 => 3, 429 => 27], array_count_values($statuses));
    }

    private function redisOrSkip(): SocketConnection
    {
        $host = getenv('NIMBUS_TEST_REDIS');
        if (!is_string($host) || $host === '') {
            self::markTestSkipped('Set NIMBUS_TEST_REDIS=host:port to run against Redis.');
        }
        return new SocketConnection($host);
    }
}

/** Yields the calling Fiber before each command, as PAM's non-blocking Redis client does. */
final readonly class YieldingConnection implements Connection
{
    public function __construct(private Connection $redis)
    {
    }

    public function command(array $arguments): mixed
    {
        if (\Fiber::getCurrent() !== null) {
            \Fiber::suspend();
        }
        return $this->redis->command($arguments);
    }
}
