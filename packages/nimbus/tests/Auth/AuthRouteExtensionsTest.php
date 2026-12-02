<?php

declare(strict_types=1);

namespace Nimbus\Tests\Auth;

use Nimbus\App;
use Nimbus\Auth\AuthRouteExtension;
use Nimbus\Auth\AuthRoutes;
use Nimbus\RateLimit\MemoryRateLimitStore;
use Nimbus\Testing\TestClient;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AuthRoutes::class)]
final class AuthRouteExtensionsTest extends TestCase
{
    public function testExtensionsRegisterUnderTheAccountPathWithTheThrottle(): void
    {
        $app = new App(discoverPackages: false);
        $extension = new class () implements AuthRouteExtension {
            public ?string $path = null;

            public int $middleware = 0;

            public function routes(App $app, string $path, array $middleware = []): void
            {
                $this->path = $path;
                $this->middleware = count($middleware);
                $route = $app->get($path . '/extra', static fn (Response $response): Response => $response->send('extra'));
                foreach ($middleware as $layer) {
                    $route->middleware($layer);
                }
            }
        };
        (new AuthRoutes(throttleStore: new MemoryRateLimitStore(), throttleBurst: 1, extensions: [$extension]))->register($app, '/account/');

        self::assertSame('/account', $extension->path);
        self::assertSame(1, $extension->middleware);
        $client = new TestClient($app);
        $client->get('/account/extra')->assertOk();
        $client->get('/account/extra')->assertStatus(429);
    }
}
