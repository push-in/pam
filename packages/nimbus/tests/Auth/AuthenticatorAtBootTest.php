<?php

declare(strict_types=1);

namespace Nimbus\Tests\Auth;

use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Middleware\AuthenticateMiddleware;
use Nimbus\RouteRegistrar;
use Nimbus\Testing\TestClient;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An application whose routes require authentication and that binds no
 * Authenticator refuses to serve, naming the routes, instead of answering 500 to
 * every request to them.
 */
#[CoversClass(App::class)]
final class AuthenticatorAtBootTest extends TestCase
{
    public function testAnAuthRouteWithoutAnAuthenticatorRefusesToListenNamingTheRoute(): void
    {
        $app = self::app();
        $app->get('/health', static fn (Response $response): Response => $response->json(['ok' => true]));
        $app->post('/posts', static fn (Response $response): Response => $response->json([], 201))->auth();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('~^Routes POST /posts require authentication, but no Nimbus\\\\Auth\\\\Authenticator is bound.*docs/nimbus/autenticacao\.md\.$~');
        $app->listen(0);
    }

    public function testCanAuthenticatedGroupsAndTheApplicationMiddlewareCountToo(): void
    {
        $app = self::app();
        $app->get('/orders/{id}', static fn (Response $response): Response => $response->json([]))->can('orders.read');
        $app->group(static function (RouteRegistrar $routes): void {
            $routes->auth()->get('/account', static fn (Response $response): Response => $response->json([]));
            $routes->auth()->delete('/account', static fn (Response $response): Response => $response->json([]));
            $routes->auth()->get('/sessions', static fn (Response $response): Response => $response->json([]));
        });
        try {
            $app->listen(0);
            self::fail('The application listened.');
        } catch (\LogicException $error) {
            self::assertStringStartsWith('Routes GET /orders/{id}, GET /account, DELETE /account and 1 more require authentication', $error->getMessage());
        }

        $global = self::app();
        $global->middleware(AuthenticateMiddleware::class);
        $this->expectExceptionMessage('The application middleware requires authentication');
        $global->listen(0);
    }

    public function testBootingFirstAndBindingTheAuthenticatorAfterwardsStillWorks(): void
    {
        $app = self::app();
        $app->get('/me', static fn (Principal $principal, Response $response): Response => $response->json(['id' => $principal->identifier()]))->auth();
        $app->boot();
        $app->container()->instance(Authenticator::class, new HeaderAuthenticator());

        $client = new TestClient($app);
        $client->get('/me')->assertStatus(401);
        $client->withHeaders(['authorization' => 'Bearer valid'])->get('/me')->assertOk()->assertJson(['id' => 'user-1']);
        self::assertNull(self::check($app));
    }

    public function testAnAuthenticatorBoundBeforeOrWhileProvidersBootIsEnough(): void
    {
        $bound = self::app();
        $bound->container()->bind(Authenticator::class, static fn (): Authenticator => new HeaderAuthenticator());
        $bound->get('/me', static fn (Response $response): Response => $response->json([]))->auth();
        self::assertNull(self::check($bound->boot()));

        $provided = self::app();
        $provided->provider(new class implements ServiceProviderInterface {
            public function register(ApplicationInterface $application): void
            {
            }

            public function boot(ApplicationInterface $application): void
            {
                \assert($application instanceof App);
                $application->container()->instance(Authenticator::class, new HeaderAuthenticator());
            }
        });
        $provided->get('/me', static fn (Response $response): Response => $response->json([]))->auth();
        self::assertNull(self::check($provided->boot()));
    }

    public function testRoutesWithoutAuthenticationAndAnAuthenticateMiddlewareInstanceNeedNoBinding(): void
    {
        $open = self::app();
        $open->get('/health', static fn (Response $response): Response => $response->json(['ok' => true]));
        self::assertNull(self::check($open->boot()));

        $app = self::app();
        $app->get('/health', static fn (Response $response): Response => $response->json(['ok' => true]));
        // An instance carries its own Authenticator; the container is not asked for one.
        $app->middleware(new AuthenticateMiddleware(new HeaderAuthenticator(), $app->container()));
        self::assertNull(self::check($app->boot()));
        (new TestClient($app))->get('/health')->assertStatus(401);
    }

    private static function app(): App
    {
        return new App(discoverPackages: false);
    }

    /** The check listen() runs, without starting a server: null when the application may serve. */
    private static function check(App $app): ?\LogicException
    {
        try {
            (new \ReflectionMethod($app, 'assertAuthenticatorBound'))->invoke($app);
        } catch (\LogicException $error) {
            return $error;
        }
        return null;
    }
}

final readonly class HeaderAuthenticator implements Authenticator
{
    public function authenticate(Request $request): ?Principal
    {
        return $request->getHeader('authorization') === 'Bearer valid' ? new BootPrincipal('user-1') : null;
    }
}

final readonly class BootPrincipal implements Principal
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
        return false;
    }
}
