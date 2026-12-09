<?php

declare(strict_types=1);

namespace Nimbus\Tests\Redis;

use Nimbus\App;
use Nimbus\Cache\CacheRecord;
use Nimbus\Http\ResponseSnapshot;
use Nimbus\Idempotency\IdempotencyRecord;
use Nimbus\Middleware\IdempotencyMiddleware;
use Nimbus\Redis\Connection;
use Nimbus\Redis\RedisIdempotencyStore;
use Nimbus\Redis\RedisPool;
use Nimbus\Redis\RedisRateLimitStore;
use Nimbus\Redis\RedisResponseCacheStore;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RedisPool::class)]
#[CoversClass(RedisIdempotencyStore::class)]
#[CoversClass(RedisResponseCacheStore::class)]
#[CoversClass(RedisRateLimitStore::class)]
final class RedisStoresTest extends TestCase
{
    public function testIdempotencyAndCacheRecordsRoundTrip(): void
    {
        $redis = new MemoryConnection();
        $snapshot = new ResponseSnapshot(201, ['content-type' => ['application/json']], "{\"id\":1}\0binary");

        $idempotency = new RedisIdempotencyStore($redis);
        $idempotency->put('k', new IdempotencyRecord('fp', $snapshot, 2_000));
        $record = $idempotency->get('k', 1_000);
        self::assertNotNull($record);
        self::assertSame('fp', $record->fingerprint);
        self::assertEquals($snapshot, $record->response);
        self::assertNull($idempotency->get('k', 2_000));
        self::assertSame(2_000, $redis->expiries['nimbus:idempotency:k']);

        $cache = new RedisResponseCacheStore($redis);
        $cache->put('page', new CacheRecord($snapshot, 2_000));
        self::assertEquals($snapshot, $cache->get('page', 1_000)?->response);
        $cache->forget('page');
        self::assertNull($cache->get('page', 1_000));
    }

    public function testThePoolReusesIdleConnections(): void
    {
        $opened = 0;
        $pool = new RedisPool(static function () use (&$opened): Connection {
            ++$opened;
            return new MemoryConnection();
        }, maxIdle: 1);

        $pool->command(['SET', 'a', '1']);
        self::assertSame('1', $pool->command(['GET', 'a']));
        self::assertSame(1, $opened);
    }

    public function testTokenBucketsAreSharedThroughRedis(): void
    {
        $host = getenv('NIMBUS_TEST_REDIS');
        if (!is_string($host) || $host === '') {
            self::markTestSkipped('Set NIMBUS_TEST_REDIS=host:port to run against Redis.');
        }
        $redis = new SocketConnection($host);
        $redis->command(['DEL', 'nimbus:rate:test']);
        $first = new RedisRateLimitStore($redis);
        $second = new RedisRateLimitStore(new SocketConnection($host));

        self::assertTrue($first->consume('test', 1, 2, 100.0)->allowed);
        self::assertTrue($second->consume('test', 1, 2, 100.0)->allowed);
        $denied = $first->consume('test', 1, 2, 100.0);
        self::assertFalse($denied->allowed);
        self::assertSame(1, $denied->retryAfterSeconds);
        self::assertTrue($second->consume('test', 1, 2, 101.0)->allowed);
    }

    public function testIdempotencyKeysStayReservedUntilTheirOwnerReleasesThem(): void
    {
        $redis = $this->redisOrSkip();
        $redis->command(['DEL', 'nimbus:test:idempotency:lock:k']);
        $store = new RedisIdempotencyStore($redis, 'nimbus:test:idempotency:');

        $first = $store->acquire('k', 30);
        self::assertIsString($first);
        self::assertNull($store->acquire('k', 30), 'a held key cannot be reserved again');
        self::assertNull((new RedisIdempotencyStore(new SocketConnection((string) getenv('NIMBUS_TEST_REDIS')), 'nimbus:test:idempotency:'))->acquire('k', 30), 'nor from another worker');
        $ttl = $redis->command(['TTL', 'nimbus:test:idempotency:lock:k']);
        self::assertTrue(is_int($ttl) && $ttl > 0 && $ttl <= 30, 'the reservation is a lease');

        $store->release('k', 'another-owner');
        self::assertNull($store->acquire('k', 30), 'only the owner releases');
        $store->release('k', $first);
        $second = $store->acquire('k', 30);
        self::assertIsString($second);
        $store->release('k', $second);
    }

    public function testConcurrentRepeatsThroughRedisRunTheHandlerOnce(): void
    {
        $redis = $this->redisOrSkip();
        // Anonymous requests share one scope, whose prefix every key carries.
        $scoped = substr(hash('sha256', ''), 0, 32) . ':pay-1';
        $redis->command(['DEL', 'nimbus:test:idempotency:' . $scoped, 'nimbus:test:idempotency:lock:' . $scoped]);
        $app = new App(discoverPackages: false);
        $calls = 0;
        $app->post('/pay', static function (Request $request, Response $response) use (&$calls): Response {
            if (++$calls === 1) {
                throw new \RuntimeException('gateway unavailable');
            }
            \Fiber::suspend(); // waiting on the payment gateway
            return $response->json(['charged' => true], 201);
        })->middleware(new IdempotencyMiddleware(new RedisIdempotencyStore($redis, 'nimbus:test:idempotency:')));
        $pay = static fn (): Request => new Request('POST', '/pay', [], ['idempotency-key' => ['pay-1']], '{"amount":10}');

        $failed = $app->handle($pay(), new Response())->export();
        $first = new \Fiber(static fn (): Response => $app->handle($pay(), new Response()));
        $first->start();
        $concurrent = $app->handle($pay(), new Response())->export();
        $first->resume();
        $charged = $first->getReturn()->export();
        $replay = $app->handle($pay(), new Response())->export();

        self::assertSame(500, $failed['status'], 'the failed attempt released the key');
        self::assertSame(409, $concurrent['status']);
        self::assertSame(['1'], $concurrent['headers']['retry-after']);
        self::assertSame(201, $charged['status']);
        self::assertSame(['true'], $replay['headers']['idempotency-replayed']);
        self::assertSame(2, $calls);
        self::assertSame(1, $redis->command(['EXISTS', 'nimbus:test:idempotency:' . $scoped]), 'the response is stored under the scoped key');
        self::assertSame(0, $redis->command(['EXISTS', 'nimbus:test:idempotency:lock:' . $scoped]), 'no reservation is left behind');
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

final class MemoryConnection implements Connection
{
    /** @var array<string, string> */
    private array $values = [];

    /** @var array<string, int> */
    public array $expiries = [];

    public function command(array $arguments): mixed
    {
        $key = (string) $arguments[1];
        return match ($arguments[0]) {
            'GET' => $this->values[$key] ?? null,
            'SET' => $this->set($key, (string) $arguments[2], isset($arguments[4]) ? (int) $arguments[4] : null),
            'DEL' => $this->delete($key),
            default => throw new \LogicException("Unsupported command {$arguments[0]}."),
        };
    }

    private function delete(string $key): int
    {
        $existed = isset($this->values[$key]);
        unset($this->values[$key]);
        return (int) $existed;
    }

    private function set(string $key, string $value, ?int $expiresAt): string
    {
        $this->values[$key] = $value;
        if ($expiresAt !== null) {
            $this->expiries[$key] = $expiresAt;
        }
        return 'OK';
    }
}
