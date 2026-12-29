<?php

declare(strict_types=1);

namespace Nimbus\Tests\Middleware;

use Nimbus\App;
use Nimbus\Middleware\ResolveTenantMiddleware;
use Nimbus\Tenancy\ChainTenantResolver;
use Nimbus\Tenancy\HeaderTenantResolver;
use Nimbus\Tenancy\MemberTenantResolver;
use Nimbus\Tenancy\SubdomainTenantResolver;
use Nimbus\Tenancy\Tenant;
use Nimbus\Tests\Tenancy\FixedTenants;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/** The ready resolvers behind ResolveTenantMiddleware in a Nimbus app. */
#[CoversNothing]
final class TenantResolversInAppTest extends TestCase
{
    public function testConcurrentRequestsOfTwoTenantsOnOneWorkerSeeTheirOwnTenant(): void
    {
        $app = $this->app();

        $first = new \Fiber(fn (): Response => $app->handle(self::request(['host' => 'acme.app.example', 'x-member-of' => 'acme']), new Response()));
        $first->start();
        $second = new \Fiber(fn (): Response => $app->handle(self::request(['host' => 'globex.app.example', 'x-member-of' => 'globex']), new Response()));
        $second->start();
        // Both handlers are suspended (waiting on I/O); resume them in the other order.
        $second->resume();
        $first->resume();

        self::assertSame(['before' => 'globex', 'after' => 'globex'], self::json($second->getReturn()));
        self::assertSame(['before' => 'acme', 'after' => 'acme'], self::json($first->getReturn()));
        self::assertSame(404, $app->handle(self::request(['host' => 'app.example']), new Response())->export()['status']);
    }

    public function testATenantHeaderWithoutMembershipIsA404(): void
    {
        $app = $this->app();

        // A member of acme asks for globex: no tenant, and the handler never runs.
        $response = $app->handle(self::request(['x-tenant' => 'globex', 'x-member-of' => 'acme']), new Response())->export();
        self::assertSame(404, $response['status']);
        self::assertStringContainsString('Tenant was not found.', $response['body']);

        $response = $app->handle(self::request(['x-tenant' => 'globex', 'x-member-of' => 'globex']), new Response());
        self::assertSame(['before' => 'globex', 'after' => 'globex'], self::json($response));

        // The header wins over the subdomain in this chain only for a member.
        $response = $app->handle(
            self::request(['host' => 'acme.app.example', 'x-tenant' => 'globex', 'x-member-of' => 'acme']),
            new Response(),
        );
        self::assertSame(['before' => 'acme', 'after' => 'acme'], self::json($response));
    }

    public function testAMemberOfOneTenantCannotPickAnotherByTheHost(): void
    {
        $app = $this->app();

        // A member of acme, no tenant header: the host names globex.
        $response = $app->handle(self::request(['host' => 'globex.app.example', 'x-member-of' => 'acme']), new Response())->export();
        self::assertSame(404, $response['status']);
        // The header check fails and the chain falls to the host of globex.
        $response = $app->handle(
            self::request(['host' => 'globex.app.example', 'x-tenant' => 'globex', 'x-member-of' => 'acme']),
            new Response(),
        )->export();
        self::assertSame(404, $response['status']);

        $response = $app->handle(self::request(['host' => 'globex.app.example', 'x-member-of' => 'globex']), new Response());
        self::assertSame(['before' => 'globex', 'after' => 'globex'], self::json($response));
    }

    private function app(): App
    {
        $app = new App(discoverPackages: false);
        $tenants = new FixedTenants(['acme', 'globex']);
        $member = static fn (Tenant $tenant, Request $request): bool => $tenant->identifier() === $request->getHeader('x-member-of');
        $app->middleware(new ResolveTenantMiddleware(new MemberTenantResolver(new ChainTenantResolver(
            new HeaderTenantResolver($tenants, $member),
            new SubdomainTenantResolver($tenants, ['app.example']),
        ), $member), $app->container()));
        $app->get('/projects', static function (Request $request, Response $response, Tenant $tenant) use ($app): Response {
            $before = $tenant->identifier();
            if (\Fiber::getCurrent() !== null) {
                \Fiber::suspend();
            }
            $after = $app->container()->get(Tenant::class);
            return $response->json(['before' => $before, 'after' => $after instanceof Tenant ? $after->identifier() : null]);
        });
        return $app;
    }

    /** @param array<string, string> $headers */
    private static function request(array $headers): Request
    {
        return new Request('GET', '/projects', [], array_map(static fn (string $value): array => [$value], $headers), '');
    }

    /** @return array<string, mixed> */
    private static function json(mixed $response): array
    {
        self::assertInstanceOf(Response::class, $response);
        $exported = $response->export();
        self::assertSame(200, $exported['status'], $exported['body']);
        $decoded = json_decode($exported['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }
}
