<?php

declare(strict_types=1);

namespace Nimbus\Tests;

use Nimbus\App;
use Nimbus\Routing\RouteBindable;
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
