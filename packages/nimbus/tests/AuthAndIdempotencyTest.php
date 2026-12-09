<?php

declare(strict_types=1);

namespace Nimbus\Tests;

use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Idempotency\IdempotencyLock;
use Nimbus\Idempotency\IdempotencyRecord;
use Nimbus\Idempotency\IdempotencyStore;
use Nimbus\Idempotency\MemoryIdempotencyStore;
use Nimbus\Middleware\AuthenticateMiddleware;
use Nimbus\Middleware\IdempotencyMiddleware;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\TestCase;

final class AuthAndIdempotencyTest extends TestCase
{
    public function testAuthenticationPublishesPrincipalInRequestScope(): void
    {
        $app = new App(discoverPackages: false);
        $authenticator = new class implements Authenticator {
            public function authenticate(Request $request): ?Principal
            {
                return $request->getHeader('authorization') === 'Bearer valid'
                    ? new TestPrincipal('user-1')
                    : null;
            }
        };
        $app->middleware(new AuthenticateMiddleware($authenticator, $app->container()));
        $app->get('/me', [AuthController::class, 'show']);

        $unauthorized = $app->handle(new Request('GET', '/me', [], [], ''), new Response())->export();
        $authorized = $app->handle(new Request(
            'GET', '/me', [], ['authorization' => ['Bearer valid']], '',
        ), new Response())->export();

        self::assertSame(401, $unauthorized['status']);
        self::assertSame('{"id":"user-1"}', $authorized['body']);
    }

    public function testIdempotencyReplaysResponseAndRejectsAnotherPayload(): void
    {
        $app = new App(discoverPackages: false);
        $calls = 0;
        $app->post('/orders', static function (Request $request, Response $response) use (&$calls): Response {
            ++$calls;
            return $response->json(['sequence' => $calls], 201);
        })->middleware(new IdempotencyMiddleware(new MemoryIdempotencyStore()));

        $first = $app->handle($this->idempotentRequest('{"amount":10}'), new Response())->export();
        $replay = $app->handle($this->idempotentRequest('{"amount":10}'), new Response())->export();
        $conflict = $app->handle($this->idempotentRequest('{"amount":20}'), new Response())->export();

        self::assertSame(1, $calls);
        self::assertSame($first['body'], $replay['body']);
        self::assertSame(['true'], $replay['headers']['idempotency-replayed']);
        self::assertSame(409, $conflict['status']);
    }

    public function testARepeatWhileTheFirstRequestRunsGetsConflictAndTheHandlerRunsOnce(): void
    {
        $app = new App(discoverPackages: false);
        $calls = 0;
        $app->post('/orders', static function (Request $request, Response $response) use (&$calls): Response {
            ++$calls;
            \Fiber::suspend(); // the handler waits on I/O, as a payment gateway call does
            return $response->json(['sequence' => $calls], 201);
        })->middleware(new IdempotencyMiddleware(new MemoryIdempotencyStore()));

        $first = new \Fiber(fn (): Response => $app->handle($this->idempotentRequest('{"amount":10}'), new Response()));
        $first->start();
        $concurrent = $app->handle($this->idempotentRequest('{"amount":10}'), new Response())->export();
        $first->resume();
        $finished = $first->getReturn();
        self::assertInstanceOf(Response::class, $finished);
        $original = $finished->export();
        $replay = $app->handle($this->idempotentRequest('{"amount":10}'), new Response())->export();

        self::assertSame(1, $calls);
        self::assertSame(409, $concurrent['status']);
        self::assertSame(['1'], $concurrent['headers']['retry-after']);
        self::assertStringContainsString('still being processed', $concurrent['body']);
        self::assertSame(201, $original['status']);
        self::assertSame($original['body'], $replay['body']);
        self::assertSame(['true'], $replay['headers']['idempotency-replayed']);
    }

    public function testAHandlerThatThrowsReleasesTheKeySoTheNextRepeatRuns(): void
    {
        $app = new App(discoverPackages: false);
        $calls = 0;
        $app->post('/orders', static function (Request $request, Response $response) use (&$calls): Response {
            if (++$calls === 1) {
                throw new \RuntimeException('gateway unavailable');
            }
            return $response->json(['sequence' => $calls], 201);
        })->middleware(new IdempotencyMiddleware(new MemoryIdempotencyStore()));

        $failed = $app->handle($this->idempotentRequest('{"amount":10}'), new Response())->export();
        $retried = $app->handle($this->idempotentRequest('{"amount":10}'), new Response())->export();

        self::assertSame(500, $failed['status']);
        self::assertSame(201, $retried['status']);
        self::assertSame(2, $calls);
    }

    public function testARepeatThatFindsTheKeyHeldReplaysWhenTheHolderStoredItsResponseMeanwhile(): void
    {
        [$app, $calls, $store] = $this->appMissingTheFirstLookup();
        $app->handle($this->idempotentRequest('{"amount":10}'), new Response());
        // The first request stored its response and still holds the key when the repeat
        // missed the record and then failed to reserve it.
        self::assertNotNull($store->inner->acquire(self::anonymousKey('order-1'), 60));
        $store->missNextLookup = true;

        $repeat = $app->handle($this->idempotentRequest('{"amount":10}'), new Response())->export();

        self::assertSame(1, $calls->count);
        self::assertSame(201, $repeat['status']);
        self::assertSame(['true'], $repeat['headers']['idempotency-replayed']);
    }

    public function testARepeatThatReservesTheKeyRightAfterTheHolderFinishedReplays(): void
    {
        [$app, $calls, $store] = $this->appMissingTheFirstLookup();
        $app->handle($this->idempotentRequest('{"amount":10}'), new Response());
        // The repeat missed the record, then reserved the key the first request had just released.
        $store->missNextLookup = true;

        $repeat = $app->handle($this->idempotentRequest('{"amount":10}'), new Response())->export();

        self::assertSame(1, $calls->count);
        self::assertSame(['true'], $repeat['headers']['idempotency-replayed']);
        self::assertNotNull($store->inner->acquire(self::anonymousKey('order-1'), 60), 'the repeat released its reservation');
    }

    public function testACancelledRequestLeavesItsKeyReservedWithoutTouchingTheStore(): void
    {
        $store = new RacingIdempotencyStore(new MemoryIdempotencyStore());
        $app = new App(discoverPackages: false);
        $calls = 0;
        $app->post('/orders', static function () use (&$calls): Response {
            ++$calls;
            // The client left: the runtime throws its cancellation into the Fiber and never
            // resumes it, so the middleware must not start store I/O on the way out.
            throw new \Pam\Internal\HttpRequestCancelled('client disconnected');
        })->middleware(new IdempotencyMiddleware($store));

        try {
            $app->handle($this->idempotentRequest('{"amount":10}'), new Response());
            self::fail('The cancellation must reach the runtime.');
        } catch (\Pam\Internal\HttpRequestCancelled) {
        }
        $repeat = $app->handle($this->idempotentRequest('{"amount":10}'), new Response())->export();

        self::assertSame(0, $store->releases, 'no store call on the cancellation path');
        self::assertNull($store->inner->acquire(self::anonymousKey('order-1'), 60), 'the lease still holds the key');
        self::assertSame(409, $repeat['status']);
        self::assertSame(['1'], $repeat['headers']['retry-after']);
        self::assertSame(1, $calls);
    }

    public function testAnAnonymousKeyCannotReachAnotherScope(): void
    {
        $app = new App(discoverPackages: false);
        $calls = 0;
        $app->post('/orders', static function (Request $request, Response $response) use (&$calls): Response {
            ++$calls;
            return $response->json(['sequence' => $calls], 201);
        })->middleware(new IdempotencyMiddleware(new MemoryIdempotencyStore()));
        $victim = new Request('POST', '/orders', [], ['idempotency-key' => ['order-1'], 'authorization' => ['Bearer alice']], '{"amount":10}');
        $app->handle($victim, new Response());

        $spelled = substr(hash('sha256', 'authorization:Bearer alice'), 0, 32) . ':order-1';
        $anonymous = $app->handle(new Request('POST', '/orders', [], ['idempotency-key' => [$spelled]], '{"amount":10}'), new Response())->export();

        self::assertSame(2, $calls, "the anonymous request ran on its own, it did not get alice's stored response");
        self::assertArrayNotHasKey('idempotency-replayed', $anonymous['headers']);
    }

    public function testAStoreThatCannotReserveKeysKeepsRunningRepeatsAndWarns(): void
    {
        $logged = property_exists(\Pam\Observability\Telemetry::class, 'entries');
        $before = $logged ? count(\Pam\Observability\Telemetry::$entries) : 0;
        $store = new class implements IdempotencyStore {
            /** @var array<string, IdempotencyRecord> */
            private array $records = [];

            public function get(string $key, int $now): ?IdempotencyRecord
            {
                return $this->records[$key] ?? null;
            }

            public function put(string $key, IdempotencyRecord $record): void
            {
                $this->records[$key] = $record;
            }
        };
        $app = new App(discoverPackages: false);
        $calls = 0;
        $app->post('/orders', static function (Request $request, Response $response) use (&$calls): Response {
            ++$calls;
            \Fiber::suspend();
            return $response->json(['sequence' => $calls], 201);
        })->middleware(new IdempotencyMiddleware($store));

        $first = new \Fiber(fn (): Response => $app->handle($this->idempotentRequest('{"amount":10}'), new Response()));
        $first->start();
        $second = new \Fiber(fn (): Response => $app->handle($this->idempotentRequest('{"amount":10}'), new Response()));
        $second->start();
        $first->resume();
        $second->resume();

        self::assertSame(2, $calls);
        if (!$logged) {
            self::markTestIncomplete('The PAM runtime logs the warning itself; it is checked outside it.');
        }
        $warnings = array_slice(\Pam\Observability\Telemetry::$entries, $before);
        self::assertSame('warning', $warnings[0]['level'] ?? null);
        self::assertSame($store::class, $warnings[0]['context']['store'] ?? null);
    }

    /**
     * An app whose idempotency store can miss one lookup, as a repeat does when the first
     * request stores its response between the repeat's lookup and its reservation.
     *
     * @return array{App, object{count: int}, RacingIdempotencyStore}
     */
    private function appMissingTheFirstLookup(): array
    {
        $store = new RacingIdempotencyStore(new MemoryIdempotencyStore());
        $calls = new class {
            public int $count = 0;
        };
        $app = new App(discoverPackages: false);
        $app->post('/orders', static function (Request $request, Response $response) use ($calls): Response {
            ++$calls->count;
            return $response->json(['sequence' => $calls->count], 201);
        })->middleware(new IdempotencyMiddleware($store));

        return [$app, $calls, $store];
    }

    private static function anonymousKey(string $key): string
    {
        return substr(hash('sha256', ''), 0, 32) . ':' . $key;
    }

    private function idempotentRequest(string $body): Request
    {
        return new Request('POST', '/orders', [], ['idempotency-key' => ['order-1']], $body);
    }
}

final readonly class TestPrincipal implements Principal
{
    public function __construct(private string $id)
    {
    }

    public function identifier(): string
    {
        return $this->id;
    }

    public function can(string $ability): bool
    {
        return $ability === 'profile.read';
    }
}

final class AuthController
{
    public function show(Principal $principal, Response $response): Response
    {
        return $response->json(['id' => $principal->identifier()]);
    }
}

final class RacingIdempotencyStore implements IdempotencyStore, IdempotencyLock
{
    public bool $missNextLookup = false;

    public int $releases = 0;

    public function __construct(public readonly MemoryIdempotencyStore $inner)
    {
    }

    public function get(string $key, int $now): ?IdempotencyRecord
    {
        if ($this->missNextLookup) {
            $this->missNextLookup = false;
            return null;
        }
        return $this->inner->get($key, $now);
    }

    public function put(string $key, IdempotencyRecord $record): void
    {
        $this->inner->put($key, $record);
    }

    public function acquire(string $key, int $leaseSeconds): ?string
    {
        return $this->inner->acquire($key, $leaseSeconds);
    }

    public function release(string $key, string $token): void
    {
        ++$this->releases;
        $this->inner->release($key, $token);
    }
}
