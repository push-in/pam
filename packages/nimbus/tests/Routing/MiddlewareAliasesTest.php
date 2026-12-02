<?php

declare(strict_types=1);

namespace Nimbus\Tests\Routing;

use Nimbus\App;
use Nimbus\Container\Container;
use Nimbus\Routing\MiddlewareAliases;
use Nimbus\Testing\TestClient;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MiddlewareAliases::class)]
final class MiddlewareAliasesTest extends TestCase
{
    public function testAliasesResolveOnRoutesAndGroups(): void
    {
        $app = new App(discoverPackages: false);
        $app->aliasMiddleware('tag', static fn (Container $container, array $arguments): MiddlewareInterface => new TagMiddleware($arguments));
        $app->get('/route', static fn (Response $response): Response => $response->send('route'))->middleware('tag:a,b');
        $app->group(static function ($routes): void {
            $routes->middleware(['tag'])->get('/group', static fn (Response $response): Response => $response->send('group'));
        });
        $client = new TestClient($app);

        $client->get('/route')->assertOk()->assertHeader('x-tag', 'a|b');
        $client->get('/group')->assertOk()->assertHeader('x-tag', '');
    }

    public function testInvalidAliasNamesAndUnknownAliasesAreRejected(): void
    {
        $aliases = MiddlewareAliases::of(new Container());
        self::assertFalse($aliases->has('tag'));
        self::assertNull($aliases->resolve(new Container(), 'tag:a'));
        foreach (['throttle', 'Tag', 'a:b', ''] as $name) {
            try {
                $aliases->alias($name, static fn (): MiddlewareInterface => new TagMiddleware([]));
                self::fail("{$name} must be rejected.");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        (new App(discoverPackages: false))->get('/x', static fn (Response $response): Response => $response)->middleware('missing:alias');
    }
}

final readonly class TagMiddleware implements MiddlewareInterface
{
    /** @param list<string> $tags */
    public function __construct(private array $tags)
    {
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        return $next->handle($request, $response)->header('x-tag', implode('|', $this->tags));
    }
}
