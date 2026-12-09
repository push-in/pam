<?php

declare(strict_types=1);

namespace Nimbus\Tests\RateLimit;

use Nimbus\App;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Cache\Store;
use Nimbus\Cache\WindowCounter;
use Nimbus\Middleware\ThrottleRequestsMiddleware;
use Nimbus\RateLimit\RateLimiter;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A burst whose requests all reach the limiter before any of them is counted, as with the
 * Redis store, where every store call yields the request's Fiber.
 */
#[CoversClass(RateLimiter::class)]
#[CoversClass(ThrottleRequestsMiddleware::class)]
#[CoversClass(Repository::class)]
#[CoversClass(MemoryStore::class)]
final class ConcurrentThrottleTest extends TestCase
{
    public function testAConcurrentBurstRunsTheHandlerOnlyUpToTheLimit(): void
    {
        $app = new App(discoverPackages: false);
        $app->container()->instance(RateLimiter::class, new RateLimiter(new Repository(new YieldingStore(new MemoryStore()))));
        $runs = 0;
        $app->post('/login', static function () use (&$runs): array {
            ++$runs;
            return ['ok' => true];
        })->throttle(3, 1);

        $statuses = $this->burst(30, static fn (): Response => $app->handle(new Request('POST', '/login', [], [], '{}'), new Response()));

        self::assertSame(3, $runs);
        self::assertSame([200 => 3, 429 => 27], array_count_values(array_map(static fn (Response $response): int => $response->export()['status'], $statuses)));
        $limited = array_values(array_filter($statuses, static fn (Response $response): bool => $response->export()['status'] === 429))[0]->export();
        self::assertGreaterThanOrEqual(1, (int) ($limited['headers']['retry-after'][0] ?? 0));
        self::assertSame(['0'], $limited['headers']['x-ratelimit-remaining']);
        $remaining = array_map(
            static fn (Response $response): string => $response->export()['headers']['x-ratelimit-remaining'][0] ?? '',
            array_values(array_filter($statuses, static fn (Response $response): bool => $response->export()['status'] === 200)),
        );
        sort($remaining);
        self::assertSame(['0', '1', '2'], $remaining, 'each passing request reports the count it got');
    }

    public function testAttemptRunsTheCallbackOnlyUpToTheLimitUnderConcurrency(): void
    {
        $limiter = new RateLimiter(new Repository(new YieldingStore(new MemoryStore())));
        $runs = 0;
        $sendOtp = static function () use (&$runs): bool {
            ++$runs;
            return true;
        };

        $results = $this->burst(20, static fn (): mixed => $limiter->attempt('otp:alice', 3, $sendOtp));

        self::assertSame(3, $runs);
        self::assertSame(3, count(array_filter($results, static fn (mixed $result): bool => $result === true)));
    }

    public function testAWindowIsNeverExtendedByLaterHits(): void
    {
        $now = 1_000;
        $store = new MemoryStore(clock: static function () use (&$now): int {
            return $now;
        });
        $cache = new Repository($store);

        self::assertSame(1, $cache->incrementWindow('hits', 1, 10));
        $now += 9;
        self::assertSame(2, $cache->incrementWindow('hits', 1, 10), 'a later hit counts in the same window');
        $now += 1;
        self::assertSame(1, $cache->incrementWindow('hits', 1, 10), 'the window ended 10 s after its first hit');
    }

    public function testAStoreWithoutAtomicCountersStillCounts(): void
    {
        $cache = new Repository(new PlainStore(new MemoryStore()));

        self::assertSame(1, $cache->incrementWindow('hits', 1, 10));
        self::assertSame(3, $cache->incrementWindow('hits', 2, 10));
    }

    /**
     * Starts `$count` Fibers, each suspended at its first store call, then resumes them in turn
     * until all finish: every request reaches the store before any of them is answered.
     *
     * @template T
     * @param \Closure(): T $request
     * @return list<T>
     */
    private function burst(int $count, \Closure $request): array
    {
        $fibers = [];
        for ($index = 0; $index < $count; ++$index) {
            $fiber = new \Fiber($request);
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

        return array_map(static fn (\Fiber $fiber): mixed => $fiber->getReturn(), $fibers);
    }
}

/** A store whose every call is a round trip that yields the calling Fiber, like Redis. */
final class YieldingStore implements Store, WindowCounter
{
    public function __construct(private readonly MemoryStore $inner)
    {
    }

    public function get(string $key): mixed
    {
        $this->roundTrip();
        return $this->inner->get($key);
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->roundTrip();
        $this->inner->put($key, $value, $seconds);
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        $this->roundTrip();
        return $this->inner->add($key, $value, $seconds);
    }

    public function increment(string $key, int $by = 1): int
    {
        $this->roundTrip();
        return $this->inner->increment($key, $by);
    }

    public function incrementWindow(string $key, int $by, int $seconds): int
    {
        // One round trip: the server runs the whole increment (Redis runs it as a Lua script).
        $this->roundTrip();
        return $this->inner->incrementWindow($key, $by, $seconds);
    }

    public function forget(string $key): void
    {
        $this->roundTrip();
        $this->inner->forget($key);
    }

    public function flush(): void
    {
        $this->roundTrip();
        $this->inner->flush();
    }

    private function roundTrip(): void
    {
        if (\Fiber::getCurrent() !== null) {
            \Fiber::suspend();
        }
    }
}

/** A store with only the `Store` operations, as an application's own store may be. */
final readonly class PlainStore implements Store
{
    public function __construct(private MemoryStore $inner)
    {
    }

    public function get(string $key): mixed
    {
        return $this->inner->get($key);
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->inner->put($key, $value, $seconds);
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        return $this->inner->add($key, $value, $seconds);
    }

    public function increment(string $key, int $by = 1): int
    {
        return $this->inner->increment($key, $by);
    }

    public function forget(string $key): void
    {
        $this->inner->forget($key);
    }

    public function flush(): void
    {
        $this->inner->flush();
    }
}
