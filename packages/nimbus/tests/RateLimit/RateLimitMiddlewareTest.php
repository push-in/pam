<?php

declare(strict_types=1);

namespace Nimbus\Tests\RateLimit;

use Nimbus\App;
use Nimbus\Http\ProblemCode;
use Nimbus\Middleware\RateLimitMiddleware;
use Nimbus\Testing\TestClient;
use Nimbus\Testing\TestResponse;
use Pam\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RateLimitMiddleware::class)]
final class RateLimitMiddlewareTest extends TestCase
{
    private mixed $remoteAddress = null;

    protected function setUp(): void
    {
        $this->remoteAddress = $_SERVER['REMOTE_ADDR'] ?? null;
    }

    protected function tearDown(): void
    {
        $_SERVER['REMOTE_ADDR'] = $this->remoteAddress;
    }

    public function testTheDefaultKeyCountsAnIpv6NetworkAsOneClient(): void
    {
        $store = new FrozenClockRateLimitStore();
        $client = $this->client(new RateLimitMiddleware(requestsPerSecond: 1, burst: 3, store: $store));

        $statuses = [];
        for ($host = 1; $host <= 50; ++$host) {
            $statuses[] = $this->post($client, sprintf('2001:db8:ab:cd%02x::%x', $host, $host))->status();
        }

        self::assertSame([200 => 3, 429 => 47], array_count_values($statuses));
        $this->post($client, '2001:db8:ab:cdff::1')
            ->assertStatus(429)
            ->assertJsonPath('code', ProblemCode::RateLimited->value);
        $this->post($client, '203.0.113.9')->assertOk();
        $this->post($client, '::ffff:203.0.113.10')->assertOk();
        self::assertSame(['2001:db8:ab:cd00::/56', '203.0.113.9', '203.0.113.10'], array_keys($store->keys));
    }

    public function testTheRefusalIsAProblemDocumentLikeEveryOtherError(): void
    {
        $client = $this->client(new RateLimitMiddleware(requestsPerSecond: 1, burst: 1, store: new FrozenClockRateLimitStore()));

        $this->post($client, '203.0.113.20')->assertOk();
        $this->post($client, '203.0.113.20')
            ->assertStatus(429)
            ->assertHeader('content-type', 'application/problem+json; charset=utf-8')
            ->assertHeader('retry-after', '1')
            ->assertJsonPath('type', 'https://pamphp.com/problems/rate-limited/')
            ->assertJsonPath('title', 'Too Many Requests')
            ->assertJsonPath('status', 429)
            ->assertJsonPath('code', ProblemCode::RateLimited->value);
    }

    public function testAKeyResolverReplacesTheDefaultKey(): void
    {
        $store = new FrozenClockRateLimitStore();
        $client = $this->client(new RateLimitMiddleware(
            requestsPerSecond: 1,
            burst: 1,
            store: $store,
            keyResolver: static fn (Request $request): string => 'token:' . ($request->getHeader('x-token') ?? 'anonymous'),
        ));

        $this->post($client, '2001:db8::1', ['x-token' => 'a'])->assertOk();
        $this->post($client, '2001:db8::2', ['x-token' => 'a'])->assertStatus(429);
        $this->post($client, '2001:db8::2', ['x-token' => 'b'])->assertOk();
        self::assertSame(['token:a', 'token:b'], array_keys($store->keys));
    }

    private function client(RateLimitMiddleware $middleware): TestClient
    {
        $app = new App(discoverPackages: false);
        $app->post('/login', static fn (): array => ['ok' => true])->middleware($middleware);
        return new TestClient($app);
    }

    /** @param array<string, string> $headers */
    private function post(TestClient $client, string $address, array $headers = []): TestResponse
    {
        $_SERVER['REMOTE_ADDR'] = $address;
        return $client->postJson('/login', [], $headers);
    }
}
