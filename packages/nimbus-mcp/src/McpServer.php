<?php

declare(strict_types=1);

namespace Nimbus\Mcp;

use Closure;
use Mcp\Server\Server;
use Mcp\Server\Builder;
use Mcp\Server\Session\Psr16SessionStore;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StdioTransport;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nimbus\App;
use Nimbus\Auth\Principal;
use Nimbus\Cache\Cache;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Container\Container;
use Nimbus\Mcp\Http\PsrBridge;
use Nimbus\Mcp\Support\CacheAdapter;
use Nimbus\Mcp\Support\ContainerAdapter;
use Nimbus\Mcp\Support\PamFiberScheduler;
use Nimbus\Mcp\Support\PamHttpFactories;
use Nimbus\Mcp\Support\RequestScopeContext;
use Nimbus\RouteRegistrar;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Http\Request;
use Pam\Http\Response;

use function Pam\Async\delay;

/**
 * One MCP server for a Nimbus application, on the official `mcp/sdk`.
 *
 * The SDK server (registry, attribute discovery, handlers) is built once per worker, on the
 * first request, and reused; every HTTP request gets its own Streamable HTTP transport, and
 * MCP sessions live in the Nimbus cache, never in this object. A session opened by an
 * authenticated principal only serves that principal.
 */
final class McpServer
{
    private ?Server $server = null;

    private int $builds = 0;

    private bool $building = false;

    /**
     * @param string|null $basePath root of the attribute discovery; null disables discovery
     * @param list<string> $discover directories under $basePath scanned for #[McpTool],
     *     #[McpResource], #[McpResourceTemplate] and #[McpPrompt]
     * @param list<string> $allowedHosts Host header values (without port) the endpoint answers;
     *     the SDK's DNS rebinding protection refuses the others with 403
     * @param list<string> $allowedOrigins browser origins allowed by CORS and the rebinding check
     * @param (Closure(Builder): void)|null $configure extra SDK builder calls (addTool(), ...)
     */
    public function __construct(
        private readonly string $name,
        private readonly string $version,
        private readonly ?string $basePath = null,
        private readonly array $discover = ['app/Mcp'],
        private readonly array $allowedHosts = ['localhost', '127.0.0.1', '[::1]'],
        private readonly array $allowedOrigins = [],
        private readonly ?Closure $configure = null,
        private readonly int $sessionTtl = 3600,
        private readonly PsrBridge $bridge = new PsrBridge(),
    ) {
    }

    /**
     * Serves the endpoint at $path (GET, POST, DELETE). The given middleware run first, then,
     * unless $authenticated is false, the container's Authenticator: without a principal the
     * request ends with 401 before it reaches the SDK. CORS preflight (OPTIONS) is answered
     * without authentication.
     *
     * @param MiddlewareInterface|callable|class-string<MiddlewareInterface>|non-empty-string ...$middleware
     */
    public function mount(
        App $app,
        string $path = '/mcp',
        bool $authenticated = true,
        MiddlewareInterface|callable|string ...$middleware,
    ): void {
        $container = $app->container();
        $handler = fn (Request $request, Response $response): Response => $this->handle($request, $response, $container);
        $app->options($path, $handler);
        $routes = $app->prefix($path);
        if ($middleware !== []) {
            $routes = $routes->middleware(array_values($middleware));
        }
        if ($authenticated) {
            $routes = $routes->auth();
        }
        $routes->group(static function (RouteRegistrar $group) use ($handler): void {
            $group->get('', $handler);
            $group->post('', $handler);
            $group->delete('', $handler);
        });
    }

    /** Answers one HTTP request of the MCP endpoint. */
    public function handle(Request $request, Response $response, Container $container): Response
    {
        PamHttpFactories::register();
        $factory = $this->bridge->factory();
        $psr = $this->bridge->request($request);
        if ($psr === null) {
            return $response->status(400)->header('content-type', 'text/plain')->send('Invalid Host header.');
        }
        $principal = $container->has(Principal::class) ? $container->get(Principal::class) : null;
        if ($principal instanceof Principal && $principal->identifier() !== '') {
            // The SDK binds a session to the principal that opened it and refuses it to others.
            $psr = $psr->withAttribute(StreamableHttpTransport::PRINCIPAL_ATTRIBUTE, $principal->identifier());
        }
        $transport = new StreamableHttpTransport(
            $psr,
            $factory,
            $factory,
            middleware: [
                new CorsMiddleware($this->allowedOrigins),
                new DnsRebindingProtectionMiddleware($this->allowedHosts, $this->allowedOrigins, $factory, $factory),
            ],
        );

        return $this->bridge->respond($this->server($container)->run($transport), $response);
    }

    /**
     * Serves MCP over stdio until the input ends (local clients: Claude Desktop, IDEs).
     *
     * @param resource $input
     * @param resource $output
     */
    public function serveStdio(Container $container, $input = \STDIN, $output = \STDOUT): int
    {
        return $this->server($container)->run(new StdioTransport($input, $output));
    }

    /** The SDK server of this worker, built on first use. */
    public function server(Container $container): Server
    {
        // The build reads the discovery cache, which may wait on I/O: requests that arrive
        // meanwhile on this worker wait for that build instead of starting their own.
        while ($this->building) {
            delay(0.001);
        }
        if ($this->server !== null) {
            return $this->server;
        }
        $this->building = true;
        try {
            return $this->server = $this->build($container);
        } finally {
            $this->building = false;
        }
    }

    /** How many times this worker built the SDK server (1 after the first request). */
    public function builds(): int
    {
        return $this->builds;
    }

    private function build(Container $container): Server
    {
        ++$this->builds;
        $repository = $container->has(Repository::class) && ($bound = $container->get(Repository::class)) instanceof Repository
            ? $bound
            : Cache::repository();
        self::warnAboutWorkerSessions($repository);
        $cache = new CacheAdapter($repository);
        // Handlers run in SDK fibers: carry the request scope in and let PAM's I/O wait there.
        $scheduler = new PamFiberScheduler();
        $builder = Server::builder()
            ->setServerInfo($this->name, $this->version)
            ->setContainer(new ContainerAdapter($container))
            ->setFiberContext(new RequestScopeContext($container, $scheduler))
            ->setFiberScheduler($scheduler)
            ->setSession(new Psr16SessionStore($cache, 'session-', $this->sessionTtl));
        if ($this->basePath !== null && $this->discover !== []) {
            // Loaded now, in the request fiber: the SDK's lazy load is not safe for two
            // request fibers of one worker when the cache read suspends.
            $builder->setDiscovery($this->basePath, $this->discover, cache: $cache)->setLazyLoading(false);
        }
        if ($this->configure !== null) {
            ($this->configure)($builder);
        }

        return $builder->build();
    }

    /**
     * Sessions in a MemoryStore belong to the worker that opened them, and `pam start` runs one
     * worker per core: most requests of a session would get 404. Logged once per worker, when it
     * builds the server.
     */
    private static function warnAboutWorkerSessions(Repository $repository): void
    {
        $workers = max((int) getenv('PAM_WORKER_COUNT'), (int) getenv('PAM_WORKERS'));
        if ($workers < 2 || !$repository->store() instanceof MemoryStore) {
            return;
        }
        error_log(\sprintf(
            'nimbus-mcp: MCP sessions are in a MemoryStore, so each of the %d workers knows only the sessions it opened '
                . 'and the others answer 404. Bind a shared cache (RedisCacheStore from pushinbr/nimbus-redis) or run one worker.',
            $workers,
        ));
    }
}
