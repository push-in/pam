<?php

declare(strict_types=1);

namespace Nimbus\Tests;

use Nimbus\App;
use Nimbus\Http\ProblemCode;
use Nimbus\RouteConstraint;
use Nimbus\Routing\RouteBindable;
use Nimbus\Testing\TestClient;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\TestCase;

final class RouteBindingTest extends TestCase
{
    public function testRouteBindableObjectsAreInjectedIntoControllerMethods(): void
    {
        $app = new App(discoverPackages: false);
        $app->get('/users/{user}', [BoundUserController::class, 'show']);

        $response = $app->handle(new Request('GET', '/users/42', [], [], ''), new Response())->export();

        self::assertSame('{"id":42}', $response['body']);
    }

    public function testScalarAndEnumParametersAreConvertedFromTheSegment(): void
    {
        $app = new App(discoverPackages: false);
        $app->get('/orders/{id}', [TypedOrderController::class, 'show']);
        $app->get('/orders/{id}/status/{status}', [TypedOrderController::class, 'byStatus']);
        $app->get('/codes/{code}', [TypedOrderController::class, 'code']);
        $client = new TestClient($app);

        $client->get('/orders/42')->assertStatus(200)->assertJsonPath('id', 42);
        $client->get('/orders/7/status/shipped')
            ->assertStatus(200)
            ->assertJsonPath('id', 7)
            ->assertJsonPath('status', 'shipped');
        $client->get('/codes/042')->assertStatus(200)->assertJsonPath('code', '042');
        self::addToAssertionCount(7);
    }

    public function testASegmentTheParameterTypeRejectsIsNotFoundInsteadOfATypeError(): void
    {
        $app = new App(discoverPackages: false);
        $app->get('/orders/{id}', [TypedOrderController::class, 'show']);
        $app->get('/orders/{id}/status/{status}', [TypedOrderController::class, 'byStatus']);
        $app->get('/closures/{id}', static fn (int $id): array => ['id' => $id]);
        $client = new TestClient($app);

        foreach (['/orders/abc', '/orders/1e3', '/orders/042', '/orders/7/status/lost', '/closures/abc'] as $path) {
            $client->get($path)
                ->assertStatus(404)
                ->assertHeader('content-type', 'application/problem+json; charset=utf-8')
                ->assertJsonPath('code', ProblemCode::NotFound->value);
        }
        self::assertSame(0, TypedOrderController::$calls);
        self::addToAssertionCount(15);
    }

    public function testAnIntegerConstraintStopsTheRouteBeforeTheController(): void
    {
        $app = new App(discoverPackages: false);
        $app->get('/orders/{id}', [TypedOrderController::class, 'show'])->where('id', RouteConstraint::Integer);
        $client = new TestClient($app);

        $client->get('/orders/abc')->assertStatus(404);
        $client->get('/orders/42')->assertStatus(200)->assertJsonPath('id', 42);
        self::assertSame(1, TypedOrderController::$calls);
        self::addToAssertionCount(3);
    }

    protected function setUp(): void
    {
        TypedOrderController::$calls = 0;
    }
}

enum OrderStatus: string
{
    case Shipped = 'shipped';
}

final class TypedOrderController
{
    public static int $calls = 0;

    /** @return array{id: int} */
    public function show(int $id): array
    {
        ++self::$calls;
        return ['id' => $id];
    }

    /** @return array{id: int, status: string} */
    public function byStatus(int $id, OrderStatus $status): array
    {
        ++self::$calls;
        return ['id' => $id, 'status' => $status->value];
    }

    /** @return array{code: string} */
    public function code(string $code): array
    {
        return ['code' => $code];
    }
}

final readonly class BoundUser implements RouteBindable
{
    public function __construct(public int $id)
    {
    }

    public static function resolveRouteBinding(string $value): static
    {
        return new self((int) $value);
    }
}

final class BoundUserController
{
    public function show(BoundUser $user, Response $response): Response
    {
        return $response->json(['id' => $user->id]);
    }
}
