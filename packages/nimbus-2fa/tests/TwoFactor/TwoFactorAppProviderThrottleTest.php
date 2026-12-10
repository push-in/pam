<?php

declare(strict_types=1);

namespace Nimbus\Tests\TwoFactor;

use Nimbus\App;
use Nimbus\Auth\LoginTokenIssuer;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Http\ClientIpResolver;
use Nimbus\RateLimit\MemoryRateLimitStore;
use Nimbus\RateLimit\RateLimitDecision;
use Nimbus\RateLimit\RateLimitStore;
use Nimbus\Testing\TestClient;
use Nimbus\TwoFactor\TwoFactorAppProvider;
use Nimbus\TwoFactor\TwoFactorServiceProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The throttle options of TwoFactorAppProvider reach the routes it registers: the given store
 * and burst limit the two-factor routes per client, and the given ClientIpResolver keys the
 * client behind trusted proxies, as for the application's own AuthRoutes.
 */
#[CoversClass(TwoFactorAppProvider::class)]
final class TwoFactorAppProviderThrottleTest extends TestCase
{
    private TwoFactorTestDatabase $database;

    private string|false $appKey;

    private mixed $remoteAddress;

    protected function setUp(): void
    {
        $this->database = TwoFactorTestDatabase::create(authTables: true);
        $this->appKey = getenv('APP_KEY');
        putenv('APP_KEY=base64:' . base64_encode(random_bytes(32)));
        $this->remoteAddress = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
    }

    protected function tearDown(): void
    {
        putenv($this->appKey === false ? 'APP_KEY' : 'APP_KEY=' . $this->appKey);
        if ($this->remoteAddress === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->remoteAddress;
        }
        $this->database->drop();
    }

    public function testTheStoreBurstAndClientIpOptionsThrottleTheTwoFactorRoutes(): void
    {
        // The application's store, shared with its own AuthRoutes: it records the keys it is asked for.
        $store = new class implements RateLimitStore {
            /** @var list<string> */
            public array $keys = [];

            private MemoryRateLimitStore $memory;

            public function __construct()
            {
                $this->memory = new MemoryRateLimitStore();
            }

            public function consume(string $key, int $requestsPerSecond, int $capacity, float $now): RateLimitDecision
            {
                $this->keys[] = $key;
                return $this->memory->consume($key, $requestsPerSecond, $capacity, $now);
            }
        };
        $app = $this->application(new TwoFactorAppProvider(
            new class implements LoginTokenIssuer {
                public function issueLoginToken(string $subject, array $abilities = ['*']): array
                {
                    return ['access_token' => 'token:' . $subject];
                }
            },
            throttleStore: $store,
            throttleBurst: 2,
            clientIp: new ClientIpResolver(['10.0.0.1']),
        ));
        $client = new TestClient($app);
        $statuses = static fn (string $forwardedFor): array => array_map(
            static fn (): int => $client->postJson('/auth/two-factor/challenge', ['challenge_token' => str_repeat('a', 64), 'code' => '000000'], ['x-forwarded-for' => $forwardedFor])->status(),
            range(1, 3),
        );

        $first = $statuses('203.0.113.7');
        self::assertNotSame(429, $first[0]);
        self::assertSame(429, $first[2], 'The burst of 2 given to the provider limits the third request: ' . json_encode($first));
        self::assertCount(3, $store->keys, 'The two-factor routes consume the store given to the provider.');
        $other = $statuses('198.51.100.9');
        self::assertNotSame(429, $other[0], 'Another client behind the trusted proxy has its own budget: ' . json_encode($other));
    }

    private function application(TwoFactorAppProvider $provider): App
    {
        $app = new App(discoverPackages: false);
        $app->container()->instance(ArcanoDatabaseProvider::class, $this->database->databases);
        $app->provider(new TwoFactorServiceProvider());
        $app->provider($provider);
        $app->boot();
        return $app;
    }
}
