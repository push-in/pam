<?php

declare(strict_types=1);

namespace Pam\Octane\Tests;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Orchestra\Testbench\TestCase;
use Pam\Octane\Cache\PageCache;
use Pam\Octane\Cache\PurgesPageCache;
use Pam\Octane\Facades\Pam;
use Pam\Octane\Http\Middleware\CacheResponse;
use Pam\Octane\PamOctaneServiceProvider;

final class PageCacheTest extends TestCase
{
    private string $log;

    protected function setUp(): void
    {
        $_SERVER['PHP_SELF'] = 'artisan';
        $this->log = sys_get_temp_dir().'/pam-octane-page-cache-'.getmypid().'/nested/log';
        @unlink($this->log);

        parent::setUp();
    }

    protected function tearDown(): void
    {
        @unlink($this->log);
        @rmdir(dirname($this->log));
        @rmdir(dirname($this->log, 2));
        parent::tearDown();
    }

    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [PamOctaneServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $config = $app->make('config');
        self::assertInstanceOf(Repository::class, $config);
        $config->set('pam-octane.server.responseCacheInvalidationLog', $this->log);
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
    }

    private function pageCache(): PageCache
    {
        $cache = $this->app?->make(PageCache::class);
        self::assertInstanceOf(PageCache::class, $cache);

        return $cache;
    }

    private function connection(): Connection
    {
        $database = $this->app?->make('db');
        self::assertInstanceOf(DatabaseManager::class, $database);
        $connection = $database->connection();
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    public function testFacadePublishesTagUrlAndAllPurgesToTheInvalidationLog(): void
    {
        self::assertNull(Pam::purge('products', ['product:42', 'products']));
        self::assertNull(Pam::purgeUrl('/products/*', 'https://example.com/a?b=1'));
        self::assertNull(Pam::purgeAll());
        self::assertSame(0, Pam::purge());
        self::assertSame(
            "products\nproduct:42\n!url /products/*\n!url https://example.com/a?b=1\n*\n",
            file_get_contents($this->log),
        );
        self::assertSame(0600, fileperms($this->log) & 0777);
    }

    public function testInvalidTagsAndUrlsAreRejected(): void
    {
        $cache = $this->pageCache();
        foreach ([['bad tag'], [str_repeat('a', 129)], ["a\nb"], ['']] as $tags) {
            try {
                $cache->purge($tags);
                self::fail('accepted '.json_encode($tags));
            } catch (\InvalidArgumentException) {
            }
        }
        foreach (['relative', "/a\n*", 'ftp://x/y', '', '/a b', "/caf\u{e9}"] as $url) {
            try {
                $cache->purgeUrl($url);
                self::fail("accepted {$url}");
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertFileDoesNotExist($this->log);
    }

    public function testTheLogIsRotatedWhenLarge(): void
    {
        $cache = new PageCache($this->log);
        for ($index = 0; $index < 9_000; $index++) {
            $cache->purge('tag-'.$index.'-'.str_repeat('x', 100));
        }
        self::assertLessThan(1024 * 1024, filesize($this->log));
    }

    public function testWithoutALogOutsideAWorkerThePurgeFails(): void
    {
        $this->expectException(\RuntimeException::class);
        (new PageCache(null))->purge('products');
    }

    public function testMiddlewareMarksCacheableResponsesAndResolvesRouteTags(): void
    {
        $product = new PageCacheProduct();
        $product->id = 42;
        $request = Request::create('/products/42');
        $route = new Route('GET', '/products/{product}', []);
        $route->bind($request);
        $route->setParameter('product', $product);
        $request->setRouteResolver(static fn (): Route => $route);

        $middleware = new CacheResponse();
        $response = $middleware->handle($request, static fn (): Response => new Response('ok'), '600', '60', 'products', 'product:{product}', 'bad tag');
        self::assertInstanceOf(Response::class, $response);
        self::assertSame('max-age=0, public, s-maxage=600, stale-while-revalidate=60', $response->headers->get('Cache-Control'));
        self::assertSame('products,product:42', $response->headers->get('Pam-Cache-Tags'));

        self::assertSame(
            CacheResponse::class.':600,60,products,product:{product}',
            CacheResponse::for(ttl: 600, staleWhileRevalidate: 60, tags: ['products', 'product:{product}']),
        );
    }

    public function testMiddlewareLeavesPersonalOrUncacheableResponsesAlone(): void
    {
        $middleware = new CacheResponse();
        $cases = [
            'cookie' => [Request::create('/'), static fn (): Response => (new Response('x'))->withCookie(cookie('session', 'abc'))],
            'raw set-cookie' => [Request::create('/'), static function (): Response {
                $response = new Response('x');
                $response->headers->set('Set-Cookie', 'a=b');

                return $response;
            }],
            'post' => [Request::create('/', 'POST'), static fn (): Response => new Response('x')],
            'server error' => [Request::create('/'), static fn (): Response => new Response('x', 500)],
            'redirect' => [Request::create('/'), static fn (): Response => new Response('x', 302)],
            'private' => [Request::create('/'), static fn (): Response => new Response('x', 200, ['Cache-Control' => 'private, max-age=60'])],
            'no-store' => [Request::create('/'), static fn (): Response => new Response('x', 200, ['Cache-Control' => 'no-store'])],
            'explicit no-cache' => [Request::create('/'), static fn (): Response => new Response('x', 200, ['Cache-Control' => 'no-cache, private'])],
        ];
        foreach ($cases as $name => [$request, $next]) {
            $response = $middleware->handle($request, $next, '600');
            self::assertInstanceOf(Response::class, $response);
            self::assertStringNotContainsString('s-maxage', (string) $response->headers->get('Cache-Control'), $name);
            self::assertFalse($response->headers->has('Pam-Cache-Tags'), $name);
        }
        $disabled = $middleware->handle(Request::create('/'), static fn (): Response => new Response('x'), '0');
        self::assertInstanceOf(Response::class, $disabled);
        self::assertStringNotContainsString('s-maxage', (string) $disabled->headers->get('Cache-Control'));
    }

    public function testMarkedResponsesVaryOnTheHeadersLaravelPicksJsonOrHtmlBy(): void
    {
        $router = $this->app?->make('router');
        self::assertInstanceOf(Router::class, $router);
        $router->get('/products/{product}', static fn () => abort(404))->middleware(CacheResponse::for(ttl: 600));
        $router->get('/catalog', static fn (Request $request) => $request->wantsJson()
            ? response()->json(['a', 'b'])
            : response('<p>catalog</p>'))->middleware(CacheResponse::for(ttl: 600));
        $router->get('/feed', static fn (Request $request) => $request->expectsJson()
            ? response()->json(['a', 'b'])
            : response('<p>feed</p>'))->middleware(CacheResponse::for(ttl: 600));

        $cases = [
            'handler 404 as JSON' => ['/products/999', ['Accept' => 'application/json'], 404, 'application/json'],
            'handler 404 for XHR' => ['/products/999', ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*'], 404, 'application/json'],
            'expectsJson() JSON for XHR' => ['/feed', ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*'], 200, 'application/json'],
            'expectsJson() HTML for PJAX' => ['/feed', ['X-Requested-With' => 'XMLHttpRequest', 'X-PJAX' => 'true', 'Accept' => '*/*'], 200, 'text/html'],
            'wantsJson() JSON' => ['/catalog', ['Accept' => 'application/json'], 200, 'application/json'],
            'wantsJson() HTML' => ['/catalog', ['Accept' => 'text/html'], 200, 'text/html'],
        ];
        foreach ($cases as $name => [$uri, $headers, $status, $type]) {
            $response = $this->get($uri, $headers);
            $response->assertStatus($status);
            self::assertStringStartsWith($type, (string) $response->headers->get('Content-Type'), $name);
            self::assertStringContainsString('s-maxage=600', (string) $response->headers->get('Cache-Control'), $name);
            self::assertSame(['Accept, X-Requested-With, X-PJAX'], $response->headers->all('vary'), $name);
        }

        // The handler's HTML error page arrives as an explicit "no-cache, private"
        // response, so it is never stored: only the JSON one was, and served to browsers.
        $html = $this->get('/products/999', ['Accept' => 'text/html']);
        $html->assertStatus(404);
        self::assertStringNotContainsString('s-maxage', (string) $html->headers->get('Cache-Control'));
    }

    public function testTheMiddlewareKeepsTheVaryTheApplicationSet(): void
    {
        $middleware = new CacheResponse();
        $cases = [
            'another header' => ['Accept-Language', 'Accept-Language, Accept, X-Requested-With, X-PJAX'],
            'already negotiated, any case' => ['accept, Accept-Language', 'accept, Accept-Language, X-Requested-With, X-PJAX'],
            'several lines' => [['Accept-Language', 'Origin'], 'Accept-Language, Origin, Accept, X-Requested-With, X-PJAX'],
            'all negotiated' => ['X-Pjax, X-Requested-With, Accept', 'X-Pjax, X-Requested-With, Accept'],
        ];
        foreach ($cases as $name => [$vary, $expected]) {
            $response = $middleware->handle(Request::create('/'), static fn (): Response => new Response('x', 200, ['Vary' => $vary]), '600');
            self::assertInstanceOf(Response::class, $response);
            self::assertSame([$expected], $response->headers->all('vary'), $name);
        }

        $unmarked = $middleware->handle(Request::create('/', 'POST'), static fn (): Response => new Response('x'), '600');
        self::assertInstanceOf(Response::class, $unmarked);
        self::assertFalse($unmarked->headers->has('Vary'), 'an unmarked response is left alone');
    }

    /**
     * The documented web route: the framework's own `web` group with the
     * stateful middleware removed. Laravel 13 lists PreventRequestForgery
     * there, which needs a session; left in, every cached page answered 500
     * "Session store not set on request." (pam-team#859).
     */
    public function testAWebRouteWithoutTheStatefulMiddlewareIsMarked(): void
    {
        $router = $this->app?->make('router');
        self::assertInstanceOf(Router::class, $router);
        $web = (new Middleware())->getMiddlewareGroups()['web'];
        $router->middlewareGroup('web', $web);
        $router->middleware(['web', CacheResponse::for(ttl: 600)])
            ->withoutMiddleware(CacheResponse::STATEFUL)
            ->get('/pam-octane/web-page', static fn (): string => 'page');

        $route = $router->getRoutes()->match(Request::create('/pam-octane/web-page'));
        $gathered = $router->gatherRouteMiddleware($route);
        foreach ($web as $class) {
            $stateful = array_filter(
                CacheResponse::STATEFUL,
                // A parent of a stateful middleware (PreventRequestForgery) reads the session too.
                static fn (string $removed): bool => is_a($class, $removed, true) || is_a($removed, $class, true),
            );
            if ($stateful !== []) {
                self::assertNotContains($class, $gathered, $class.' still runs');
            }
        }

        $response = $this->get('/pam-octane/web-page');
        $response->assertOk();
        self::assertSame('page', $response->getContent());
        self::assertStringContainsString('s-maxage=600', (string) $response->headers->get('Cache-Control'));
        self::assertSame([], $response->headers->getCookies());
    }

    public function testTheMiddlewareAliasIsRegistered(): void
    {
        $router = $this->app?->make('router');
        self::assertInstanceOf(Router::class, $router);
        self::assertSame(CacheResponse::class, $router->getMiddleware()['pam.cache'] ?? null);
    }

    public function testModelChangesPurgeTheirTagsAfterCommit(): void
    {
        $connection = $this->connection();
        $schema = $connection->getSchemaBuilder();
        $schema->create('page_cache_products', static function ($table): void {
            $table->id();
            $table->string('name');
        });

        $product = PageCacheProduct::query()->create(['name' => 'a']);
        self::assertSame("page_cache_products\npage_cache_products:1\n", file_get_contents($this->log));

        $connection->transaction(function () use ($product): void {
            $product->update(['name' => 'b']);
            self::assertSame("page_cache_products\npage_cache_products:1\n", file_get_contents($this->log), 'not before commit');
        });
        self::assertSame(2, substr_count((string) file_get_contents($this->log), "page_cache_products:1\n"));

        try {
            $connection->transaction(static function () use ($product): void {
                $product->update(['name' => 'c']);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        self::assertSame(2, substr_count((string) file_get_contents($this->log), "page_cache_products:1\n"), 'rolled back changes purge nothing');

        $product->delete();
        self::assertSame(3, substr_count((string) file_get_contents($this->log), "page_cache_products:1\n"));
    }
}

/** @property int $id */
final class PageCacheProduct extends Model
{
    use PurgesPageCache;

    public $timestamps = false;

    protected $table = 'page_cache_products';

    protected $guarded = [];
}
