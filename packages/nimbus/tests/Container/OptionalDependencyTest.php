<?php

declare(strict_types=1);

namespace Nimbus\Tests\Container;

use Nimbus\App;
use Nimbus\Container\Container;
use Nimbus\Testing\TestClient;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Board #1110: a class or interface parameter that nothing can resolve takes its default (or
 * null when it accepts null) instead of failing, as `?Tenant $tenant = null` on a route with
 * `ResolveTenantMiddleware(required: false)`.
 */
#[CoversClass(Container::class)]
final class OptionalDependencyTest extends TestCase
{
    /** The tenancy case end to end: an optional middleware puts the entry in the request scope or not. */
    public function testARouteHandlerGetsTheScopedEntryOrNull(): void
    {
        $app = new App(discoverPackages: false);
        $app->middleware(new OptionalClockMiddleware($app->container()));
        $app->get(
            '/whoami',
            static fn (Response $response, ?OptionalClock $clock = null): Response
                => $response->json(['clock' => $clock === null ? null : $clock::class]),
        );
        $client = new TestClient($app);

        $client->get('/whoami')->assertStatus(200)->assertJsonPath('clock', null);
        $client->get('/whoami', ['x-clock' => 'fixed'])->assertStatus(200)->assertJsonPath('clock', FixedClock::class);
        $client->get('/whoami')->assertStatus(200)->assertJsonPath('clock', null);
        self::addToAssertionCount(6);
    }

    public function testAnUnboundNullableInterfaceWithANullDefaultIsNull(): void
    {
        $resolved = (new Container())->callFunction(static fn (?OptionalClock $clock = null): ?OptionalClock => $clock);

        self::assertNull($resolved);
    }

    public function testAnUnboundNullableInterfaceWithoutADefaultIsNull(): void
    {
        $resolved = (new Container())->callFunction(static fn (?OptionalClock $clock): ?OptionalClock => $clock);

        self::assertNull($resolved);
    }

    public function testAConstructorWithAnUnboundOptionalInterfaceIsBuilt(): void
    {
        $service = (new Container())->get(ServiceWithOptionalClock::class);

        self::assertInstanceOf(ServiceWithOptionalClock::class, $service);
        self::assertNull($service->clock);
    }

    public function testANullableScalarStillTakesItsDefault(): void
    {
        self::assertNull((new Container())->callFunction(static fn (?int $limit = null): ?int => $limit));
    }

    public function testAnUnboundInterfaceTakesAnObjectDefaultBuiltPerCall(): void
    {
        $container = new Container();
        $handler = static fn (OptionalClock $clock = new FixedClock()): OptionalClock => $clock;

        $first = $container->callFunction($handler);
        $second = $container->callFunction($handler);

        self::assertInstanceOf(FixedClock::class, $first);
        self::assertNotSame($first, $second);
    }

    public function testAnUnboundAbstractClassIsNull(): void
    {
        $resolved = (new Container())->callFunction(static fn (?AbstractClock $clock = null): ?AbstractClock => $clock);

        self::assertNull($resolved);
    }

    public function testABoundInterfaceWinsOverTheDefault(): void
    {
        $container = new Container();
        $container->singleton(OptionalClock::class, FixedClock::class);

        $resolved = $container->callFunction(static fn (?OptionalClock $clock = null): ?OptionalClock => $clock);

        self::assertInstanceOf(FixedClock::class, $resolved);
    }

    public function testAnInstanceInTheRequestScopeWinsOverTheDefault(): void
    {
        $container = new Container();
        $clock = new FixedClock();
        $container->beginScope([OptionalClock::class => $clock]);

        try {
            $resolved = $container->callFunction(static fn (?OptionalClock $clock = null): ?OptionalClock => $clock);
        } finally {
            $container->endScope();
        }

        self::assertSame($clock, $resolved);
    }

    public function testAProvidedObjectWinsOverTheDefault(): void
    {
        $clock = new FixedClock();

        $resolved = (new Container())->callFunction(
            static fn (?OptionalClock $clock = null): ?OptionalClock => $clock,
            provided: [$clock],
        );

        self::assertSame($clock, $resolved);
    }

    public function testAConcreteClassWithANullDefaultIsStillBuilt(): void
    {
        $resolved = (new Container())->callFunction(static fn (?SystemClock $clock = null): ?SystemClock => $clock);

        self::assertInstanceOf(SystemClock::class, $resolved);
    }

    public function testAnErrorWhileBuildingAnOptionalDependencyIsNotSwallowed(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('clock hardware missing');

        (new Container())->callFunction(static fn (?ExplodingClock $clock = null): ?ExplodingClock => $clock);
    }

    public function testAnOptionalClassThatCannotBeAutowiredStillReportsWhy(): void
    {
        $this->expectExceptionMessage('Unable to resolve parameter $zone for ' . ZonedClock::class . '::__construct()');

        (new Container())->callFunction(static fn (?ZonedClock $clock = null): ?ZonedClock => $clock);
    }

    public function testARequiredUnboundInterfaceStillFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Container entry ' . OptionalClock::class . ' is not bound and is not a class.');

        (new Container())->callFunction(static fn (OptionalClock $clock): OptionalClock => $clock);
    }

    public function testANullableUnionTakesNullAsBefore(): void
    {
        $resolved = (new Container())->callFunction(
            static fn (OptionalClock|AbstractClock|null $clock = null): OptionalClock|AbstractClock|null => $clock,
        );

        self::assertNull($resolved);
    }

    public function testARequiredUnionStillCannotBeResolved(): void
    {
        $this->expectExceptionMessage('Unable to resolve parameter $clock for {closure');

        (new Container())->callFunction(
            static fn (OptionalClock|AbstractClock $clock): OptionalClock|AbstractClock => $clock,
        );
    }

    public function testAnIntersectionWithANullDefaultTakesNullAsBefore(): void
    {
        $resolved = (new Container())->callFunction(
            static fn ((OptionalClock&\Countable)|null $clock = null): ?OptionalClock => $clock,
        );

        self::assertNull($resolved);
    }
}

interface OptionalClock
{
}

final class FixedClock implements OptionalClock
{
}

abstract class AbstractClock
{
}

final class ExplodingClock
{
    public function __construct()
    {
        throw new \DomainException('clock hardware missing');
    }
}

final readonly class ServiceWithOptionalClock
{
    public function __construct(public ?OptionalClock $clock = null)
    {
    }
}

final class SystemClock
{
}

final readonly class ZonedClock
{
    public function __construct(public string $zone)
    {
    }
}

final readonly class OptionalClockMiddleware implements MiddlewareInterface
{
    public function __construct(private Container $container)
    {
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        if ($request->getHeader('x-clock') !== null) {
            $this->container->scopedInstance(OptionalClock::class, new FixedClock());
        }
        return $next->handle($request, $response);
    }
}
