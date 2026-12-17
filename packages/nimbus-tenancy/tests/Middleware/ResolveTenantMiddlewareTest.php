<?php

declare(strict_types=1);

namespace Nimbus\Tests\Middleware;

use Nimbus\Container\Container;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Middleware\ResolveTenantMiddleware;
use Nimbus\Tenancy\Tenant;
use Nimbus\Tenancy\TenantContext;
use Nimbus\Tenancy\TenantResolver;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ResolveTenantMiddleware::class)]
final class ResolveTenantMiddlewareTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        $this->container = new Container();
        $this->container->beginScope();
    }

    protected function tearDown(): void
    {
        $this->container->endScope();
    }

    public function testARequiredTenantThatIsNotFoundIsA404AndTheHandlerDoesNotRun(): void
    {
        $handler = new RecordingHandler($this->container);

        try {
            (new ResolveTenantMiddleware(self::resolver(null), $this->container))
                ->process(self::request(), new Response(), $handler);
            self::fail('A missing required tenant must not reach the handler.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->status);
            self::assertSame(ProblemCode::NotFound, $exception->problemCode);
            self::assertSame('Tenant was not found.', $exception->getMessage());
        }
        self::assertSame(0, $handler->calls);
    }

    public function testAnOptionalTenantThatIsNotFoundRunsTheHandlerWithoutATenant(): void
    {
        $handler = new RecordingHandler($this->container);

        $result = (new ResolveTenantMiddleware(self::resolver(null), $this->container, required: false))
            ->process(self::request(), new Response(), $handler);

        self::assertSame($handler->response, $result);
        self::assertSame(1, $handler->calls);
        self::assertNull($handler->tenant);
        self::assertNull($handler->context);
    }

    public function testAResolvedTenantIsScopedForTheRequest(): void
    {
        $tenant = new readonly class implements Tenant {
            public function identifier(): string
            {
                return 'acme';
            }
        };
        $handler = new RecordingHandler($this->container);

        $result = (new ResolveTenantMiddleware(self::resolver($tenant), $this->container))
            ->process(self::request(), new Response(), $handler);

        self::assertSame($handler->response, $result);
        self::assertSame($tenant, $handler->tenant);
        self::assertInstanceOf(TenantContext::class, $handler->context);
        self::assertSame($tenant, $handler->context->tenant);

        // Scoped, not a singleton: the next request scope starts without it.
        $this->container->endScope();
        $this->container->beginScope();
        self::assertFalse($this->container->has(Tenant::class));
        self::assertFalse($this->container->has(TenantContext::class));
    }

    public function testTheResolverReceivesTheRequest(): void
    {
        $request = self::request();
        $resolver = new class implements TenantResolver {
            public ?Request $seen = null;

            public function resolve(Request $request): ?Tenant
            {
                $this->seen = $request;
                return null;
            }
        };

        (new ResolveTenantMiddleware($resolver, $this->container, required: false))
            ->process($request, new Response(), new RecordingHandler($this->container));

        self::assertSame($request, $resolver->seen);
    }

    private static function request(): Request
    {
        return new Request('GET', '/projects', ['host' => 'acme.example.com'], [], '');
    }

    private static function resolver(?Tenant $tenant): TenantResolver
    {
        return new readonly class ($tenant) implements TenantResolver {
            public function __construct(private ?Tenant $tenant)
            {
            }

            public function resolve(Request $request): ?Tenant
            {
                return $this->tenant;
            }
        };
    }
}

/** What a handler sees in the container while it runs. */
final class RecordingHandler implements RequestHandlerInterface
{
    public int $calls = 0;

    public ?Tenant $tenant = null;

    public ?TenantContext $context = null;

    public Response $response;

    public function __construct(private readonly Container $container)
    {
        $this->response = (new Response())->status(200);
    }

    public function handle(Request $request, Response $response): Response
    {
        $this->calls++;
        if ($this->container->has(Tenant::class)) {
            $tenant = $this->container->get(Tenant::class);
            $this->tenant = $tenant instanceof Tenant ? $tenant : null;
        }
        if ($this->container->has(TenantContext::class)) {
            $context = $this->container->get(TenantContext::class);
            $this->context = $context instanceof TenantContext ? $context : null;
        }
        return $this->response;
    }
}
