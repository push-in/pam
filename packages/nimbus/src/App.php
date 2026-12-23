<?php

declare(strict_types=1);

namespace Nimbus;

use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Contracts\Package\ServiceProviderInterface;
use Pam\Contracts\Transport\TransportCapability;
use Pam\Contracts\Transport\TransportProviderInterface;
use Nimbus\CallableRequestHandler;
use Nimbus\Container\Container;
use Nimbus\HandlerResolver;
use Nimbus\Http\HttpException;
use Nimbus\PackageDiscovery;
use Nimbus\PendingRoute;
use Nimbus\Pipeline;
use Nimbus\Router;
use Nimbus\RoutingResultType;
use Nimbus\RouteRegistrar;
use Nimbus\Lifecycle\RequestLifecycleObserver;
use Nimbus\Runtime\Background;
use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server as HttpServer;
use Pam\Internal\Runtime;

final class App implements ApplicationInterface
{
    private readonly Router $router;

    private readonly Container $container;

    private readonly HandlerResolver $handlerResolver;

    /** @var list<MiddlewareInterface|callable> */
    private array $middleware = [];

    /** @var list<ServiceProviderInterface> */
    private array $providers = [];

    /** @var array<string, TransportProviderInterface> */
    private array $transports = [];

    private ?Pipeline $pipeline = null;

    /**
     * Each route's handler with its middleware, built on its first request
     * (routes no longer change once the application is frozen).
     *
     * @var \WeakMap<Route, RequestHandlerInterface>|null
     */
    private ?\WeakMap $routeHandlers = null;

    private ?object $psrHandler = null;

    /** @var list<object> */
    private array $psrMiddleware = [];

    private ?\Closure $errorHandler = null;

    private \Nimbus\Http\ErrorRenderer $errorRenderer;

    private bool $frozen = false;

    /** @var list<RequestLifecycleObserver> */
    private array $observers = [];

    private ?Background $background = null;

    /** @var list<class-string> */
    private array $commands = [];

    /**
     * Providers registered by package discovery, by class, until the application
     * registers the same class itself.
     *
     * @var array<class-string, ServiceProviderInterface>
     */
    private array $discoveredProviders = [];

    public function __construct(bool $discoverPackages = true, ?Container $container = null)
    {
        $this->container = $container ?? new Container();
        $this->router = new Router($this->container);
        $this->handlerResolver = new HandlerResolver($this->container);
        $this->container->instance(self::class, $this);
        $this->container->instance(Container::class, $this->container);
        // PSR-3 logging goes to the runtime's structured log unless the application binds its own.
        if (interface_exists(\Psr\Log\LoggerInterface::class) && class_exists(\Pam\Observability\Logger::class)) {
            $this->container->singleton(\Psr\Log\LoggerInterface::class, \Pam\Observability\Logger::class);
        }
        // One authorization gate per application, used by can() routes.
        $this->container->singleton(\Nimbus\Auth\Gate::class);
        // Signed routes use APP_KEY unless the application binds its own signer.
        $this->container->singleton(
            \Nimbus\Security\UrlSigner::class,
            static fn (): \Nimbus\Security\UrlSigner => \Nimbus\Security\UrlSigner::fromEnvironment(),
        );
        $this->errorRenderer = new \Nimbus\Http\ProblemDetailsRenderer();
        $this->container->singleton(
            \Nimbus\Http\ErrorRenderer::class,
            fn (): \Nimbus\Http\ErrorRenderer => $this->errorRenderer,
        );
        // Named limiters and throttle() counters, in the app's cache repository when it binds one.
        $this->container->singleton(
            \Nimbus\RateLimit\RateLimiter::class,
            static fn (Container $container): \Nimbus\RateLimit\RateLimiter => new \Nimbus\RateLimit\RateLimiter(
                $container->has(\Nimbus\Cache\Repository::class)
                && ($repository = $container->get(\Nimbus\Cache\Repository::class)) instanceof \Nimbus\Cache\Repository
                    ? $repository
                    : \Nimbus\Cache\Cache::repository(),
            ),
        );
        // bin/nimbus and Schedule::command() run the application's console commands through it.
        $this->container->singleton(
            \Nimbus\Console\Kernel::class,
            fn (): \Nimbus\Console\Kernel => new \Nimbus\Console\Kernel($this, getcwd() ?: '.'),
        );
        // One request context per request, filled by middleware and read by actions.
        $this->container->scoped(\Nimbus\Http\RequestContext::class);

        if ($discoverPackages) {
            $root = getcwd();
            if (is_string($root)) {
                foreach (PackageDiscovery::providers($root) as $providerClass) {
                    $provider = new $providerClass();
                    $this->provider($provider);
                    $this->discoveredProviders[$providerClass] = $provider;
                }
            }
        }
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function get(string $path, callable|string|array $handler): PendingRoute
    {
        return $this->registerRoute('GET', $path, $handler);
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function post(string $path, callable|string|array $handler): PendingRoute
    {
        return $this->registerRoute('POST', $path, $handler);
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function put(string $path, callable|string|array $handler): PendingRoute
    {
        return $this->registerRoute('PUT', $path, $handler);
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function patch(string $path, callable|string|array $handler): PendingRoute
    {
        return $this->registerRoute('PATCH', $path, $handler);
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function delete(string $path, callable|string|array $handler): PendingRoute
    {
        return $this->registerRoute('DELETE', $path, $handler);
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function head(string $path, callable|string|array $handler): PendingRoute
    {
        return $this->registerRoute('HEAD', $path, $handler);
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function options(string $path, callable|string|array $handler): PendingRoute
    {
        return $this->registerRoute('OPTIONS', $path, $handler);
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function route(string $method, string $path, callable|string|array $handler): self
    {
        $this->registerRoute($method, $path, $handler);
        return $this;
    }

    public function container(): Container
    {
        return $this->container;
    }

    /** The disks registered by `Storage\StorageServiceProvider`. */
    public function storage(): \Nimbus\Storage\StorageManager
    {
        try {
            $storage = $this->container->get(\Nimbus\Storage\StorageManager::class);
        } catch (\RuntimeException $error) {
            throw new \LogicException('Register Nimbus\\Storage\\StorageServiceProvider to use storage().', 0, $error);
        }
        return $storage instanceof \Nimbus\Storage\StorageManager
            ? $storage
            : throw new \LogicException('Register Nimbus\\Storage\\StorageServiceProvider to use storage().');
    }

    /** The authorization gate: abilities, policies and before() hooks checked by `can()` routes. */
    public function gate(): \Nimbus\Auth\Gate
    {
        $gate = $this->container->get(\Nimbus\Auth\Gate::class);
        return $gate instanceof \Nimbus\Auth\Gate ? $gate : throw new \LogicException('The container binds another Gate.');
    }

    /** Boot providers and freeze application configuration without serving a request. */
    public function boot(): self
    {
        $this->freeze();
        return $this;
    }

    public function prefix(string $prefix): RouteRegistrar
    {
        return new RouteRegistrar($this, $prefix);
    }

    /** @param callable(RouteRegistrar): void $routes */
    public function group(callable $routes): void
    {
        (new RouteRegistrar($this))->group($routes);
    }

    /**
     * @param class-string $controller
     * @param callable(RouteRegistrar): void $routes
     */
    public function controller(string $controller, callable $routes): void
    {
        (new RouteRegistrar($this))->controller($controller, $routes);
    }

    /**
     * @param class-string $controller
     * @param ?callable(RouteRegistrar): void $routes
     */
    public function resource(string $path, string $controller, ?callable $routes = null): void
    {
        (new RouteRegistrar($this))->resource($path, $controller, $routes);
    }

    /** Loads the application's routes file, which receives the router as `$router`. */
    public function routes(string $file): self
    {
        (new RouteRegistrar($this))->load($file);
        return $this;
    }

    /**
     * The route table, for packages that read it (pushinbr/nimbus-openapi builds the
     * OpenAPI document from it). Register routes through the App methods.
     */
    public function router(): Router
    {
        return $this->router;
    }

    /** @param MiddlewareInterface|callable|class-string<MiddlewareInterface> $middleware */
    public function middleware(object|callable|string $middleware): self
    {
        $this->assertMutable();
        if (is_string($middleware)) {
            if (is_a($middleware, MiddlewareInterface::class, true)) {
                $middleware = new \Nimbus\ContainerMiddleware($this->container, $middleware);
            }
        }
        if (interface_exists(\Psr\Http\Server\MiddlewareInterface::class)
            && $middleware instanceof \Psr\Http\Server\MiddlewareInterface
        ) {
            $this->psrMiddleware[] = $middleware;
            return $this;
        }
        if (is_object($middleware) && !$middleware instanceof MiddlewareInterface && !method_exists($middleware, '__invoke')) {
            throw new \InvalidArgumentException('Middleware must implement a Pam/PSR contract or be callable.');
        }
        $this->middleware[] = $middleware;
        return $this;
    }

    /**
     * Registers a route middleware alias: `->middleware('name:a,b')` calls `$factory` with the
     * container and `['a', 'b']` (pushinbr/nimbus-permission registers `role` and `permission`).
     *
     * @param \Closure(\Nimbus\Container\Container, list<string>): (MiddlewareInterface|callable) $factory
     */
    public function aliasMiddleware(string $name, \Closure $factory): self
    {
        \Nimbus\Routing\MiddlewareAliases::of($this->container)->alias($name, $factory);
        return $this;
    }

    public function handler(object|callable $handler): self
    {
        $this->assertMutable();
        $this->psrHandler = is_object($handler) ? $handler : \Closure::fromCallable($handler);
        return $this;
    }

    /**
     * Registers a service provider; it boots with the application.
     *
     * A provider of a class that package discovery already registered replaces the
     * discovered one, as Laravel's `dont-discover` would: its `register()` runs after
     * the discovered one (so its bindings win) and only it boots, in this position.
     */
    public function provider(ServiceProviderInterface $provider): self
    {
        $this->assertMutable();
        $discovered = $this->discoveredProviders[$provider::class] ?? null;
        if ($discovered !== null && $discovered !== $provider) {
            unset($this->discoveredProviders[$provider::class]);
            $this->providers = array_values(array_filter(
                $this->providers,
                static fn (ServiceProviderInterface $registered): bool => $registered !== $discovered,
            ));
        }
        $provider->register($this);
        $this->providers[] = $provider;
        return $this;
    }

    public function transport(TransportProviderInterface $provider): self
    {
        $this->assertMutable();
        $descriptor = $provider->descriptor();
        if (!$descriptor->supports(TransportCapability::Publish)
            && !$descriptor->supports(TransportCapability::Consume)
        ) {
            throw new \InvalidArgumentException(
                "Transport {$descriptor->id} must support publishing or consuming.",
            );
        }
        if (isset($this->transports[$descriptor->id])) {
            throw new \LogicException("Transport {$descriptor->id} is already registered.");
        }
        $this->transports[$descriptor->id] = $provider;
        ksort($this->transports, SORT_STRING);
        return $this;
    }

    /** @return array<string, TransportProviderInterface> */
    public function transports(): array
    {
        return $this->transports;
    }

    public function onError(callable $handler): self
    {
        $this->assertMutable();
        $this->errorHandler = \Closure::fromCallable($handler);
        return $this;
    }

    /**
     * Replaces the body of HTTP errors (problem+json by default), router 404/405 and
     * validation 422 included. `LaravelErrorRenderer` writes Laravel's `{"message"}` bodies.
     */
    public function renderErrorsWith(\Nimbus\Http\ErrorRenderer $renderer): self
    {
        $this->assertMutable();
        $this->errorRenderer = $renderer;
        return $this;
    }

    /**
     * The `json_encode()` flags of the JSON responses Nimbus writes for this worker,
     * for example `JsonEncoding::LARAVEL` for the bytes a Laravel service sent.
     */
    public function jsonEncoding(int $flags): self
    {
        $this->assertMutable();
        \Nimbus\Http\JsonEncoding::use($flags);
        return $this;
    }

    /**
     * Console commands of the application besides those discovered in `app/Console/Commands`
     * (symfony/console commands, usually `Nimbus\Console\Command`).
     *
     * @param list<class-string> $commands
     */
    public function commands(array $commands): self
    {
        $this->assertMutable();
        foreach ($commands as $command) {
            if (!class_exists($command) || !is_subclass_of($command, \Symfony\Component\Console\Command\Command::class)) {
                throw new \InvalidArgumentException("{$command} is not a console command class.");
            }
            // A provider registered twice (discovered, then explicit) lists its commands once.
            if (!in_array($command, $this->commands, true)) {
                $this->commands[] = $command;
            }
        }
        return $this;
    }

    /** @return list<class-string> The commands registered with `commands()`. */
    public function commandClasses(): array
    {
        return $this->commands;
    }

    /** The named rate limiters used by `rateLimit()` routes (`RateLimiter::for()`). */
    public function rateLimiter(): \Nimbus\RateLimit\RateLimiter
    {
        $limiter = $this->container->get(\Nimbus\RateLimit\RateLimiter::class);
        return $limiter instanceof \Nimbus\RateLimit\RateLimiter
            ? $limiter
            : throw new \LogicException('The container binds another RateLimiter.');
    }

    public function observe(RequestLifecycleObserver $observer): self
    {
        $this->assertMutable();
        $this->observers[] = $observer;
        return $this;
    }

    /**
     * Queue workers and the scheduler of this application. They run on the
     * ticks PAM sends to task workers (`--task-workers N`), or in a dedicated
     * process through Background::run().
     */
    public function background(): Background
    {
        return $this->background ??= new Background();
    }

    /** @param array<string, mixed> $options */
    public function listen(int $port, string $host = '127.0.0.1', array $options = []): void
    {
        $this->freeze();
        $this->assertAuthenticatorBound();
        if ($this->psrHandler !== null) {
            Runtime::registerPsrHandler($this->psrHandler);
            foreach ($this->psrMiddleware as $middleware) {
                Runtime::registerMiddleware($middleware);
            }
            Runtime::listen($port, $host, $options);
            return;
        }
        foreach ($this->router->routes() as $route) {
            Runtime::describeRoute($route->method, $route->path);
        }
        HttpServer::create($this->handle(...))->listen($port, $host, $options);
    }

    public function handle(Request $request, Response $response): Response
    {
        $this->freeze();
        // A task-worker tick runs jobs, not a request: jobs open scopes of their own
        // (ArcanoTenancy::run()), which an enclosing request scope would refuse.
        $scoped = $this->background === null || !$this->background->handles($request);
        if ($scoped) {
            $this->container->beginScope([Request::class => $request, Response::class => $response]);
        }
        $failure = null;
        $startedObservers = [];
        try {
            foreach ($this->observers as $observer) {
                $observer->starting($request);
                $startedObservers[] = $observer;
            }
            if ($this->background !== null) {
                $answered = $this->background->answer($request, $response);
                if ($answered !== null) {
                    return $answered;
                }
            }
            $handled = $this->pipeline?->handle($request, $response)
                ?? throw new \LogicException('Nimbus pipeline was not compiled.');
            return $this->finalizeResponse($request, $handled);
        } catch (\Throwable $error) {
            $failure = $error;
            // The client went away: the runtime answers 499 and nothing is logged as an error.
            for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause::class === 'Pam\\Internal\\HttpRequestCancelled') {
                    throw $cause;
                }
            }
            if ($error instanceof HttpException) {
                return $this->finalizeResponse($request, $this->errorRenderer->render($error, $request, $response));
            }
            $handler = $this->errorHandler;
            if ($handler === null) {
                \Pam\Observability\Telemetry::log('error', 'Unhandled Nimbus exception', [
                    'exception' => $error::class,
                    'message' => $error->getMessage(),
                    'file' => $error->getFile(),
                    'line' => $error->getLine(),
                ]);
                return $this->finalizeResponse($request, $this->errorRenderer->render(
                    new HttpException(500, \Nimbus\Http\ProblemCode::InternalError, 'Internal Server Error', [], $error),
                    $request,
                    $response,
                ));
            }
            $result = $handler($error, $response);
            if (!$result instanceof Response) {
                throw new \UnexpectedValueException('The Pam error handler must return Response.');
            }
            return $this->finalizeResponse($request, $result);
        } finally {
            foreach (array_reverse($startedObservers) as $observer) {
                try {
                    $observer->finished($request, $response, $failure);
                } catch (\Throwable $observerError) {
                    \Pam\Observability\Telemetry::log('error', 'PAM request observer failed during cleanup', [
                        'observer' => $observer::class,
                        'exception' => $observerError::class,
                        'message' => $observerError->getMessage(),
                    ]);
                }
            }
            if ($scoped) {
                $this->container->endScope();
            }
        }
    }

    private function finalizeResponse(Request $request, Response $response): Response
    {
        return $request->method === 'HEAD' ? $response->send(null) : $response;
    }

    private function dispatchRoute(Request $request, Response $response): Response
    {
        $result = $this->router->match($request->method, $request->path);
        if ($result->type === RoutingResultType::NotFound) {
            throw new HttpException(404, \Nimbus\Http\ProblemCode::NotFound, 'Route not found.');
        }
        if ($result->type === RoutingResultType::MethodNotAllowed) {
            if ($request->method === 'OPTIONS') {
                return $response
                    ->status(204)
                    ->header('allow', implode(', ', $result->allowedMethods));
            }
            $response->header('allow', implode(', ', $result->allowedMethods));
            throw new HttpException(
                405,
                \Nimbus\Http\ProblemCode::MethodNotAllowed,
                'Method Not Allowed',
            );
        }
        $route = $result->route ?? throw new \LogicException('A matched route must contain a handler.');
        $this->container->scopedInstance(\Nimbus\Route::class, $route);
        $request = $request->withRouteParameters($result->parameters);
        $this->routeHandlers ??= new \WeakMap();
        $handler = $this->routeHandlers[$route] ??= $route->middleware === []
            ? new CallableRequestHandler($route->handler)
            : new Pipeline($route->middleware, new CallableRequestHandler($route->handler));
        return $handler->handle($request, $response);
    }

    private function freeze(): void
    {
        if ($this->frozen) {
            return;
        }
        foreach ($this->providers as $provider) {
            $provider->boot($this);
        }
        $this->pipeline = new Pipeline(
            $this->middleware,
            new CallableRequestHandler($this->dispatchRoute(...)),
        );
        $this->frozen = true;
    }

    /**
     * A route that requires authentication (`->auth()`, `->can()`, an authenticated
     * group) resolves `Auth\Authenticator` on every request. Without one bound, every
     * such request would answer 500; refuse to serve instead, naming the routes.
     * Checked when the server starts, not in boot(): code that boots first and binds
     * the Authenticator afterwards (tests with `TestClient::actingAs()`) keeps working.
     */
    private function assertAuthenticatorBound(): void
    {
        if ($this->container->has(\Nimbus\Auth\Authenticator::class)) {
            return;
        }
        // Only the class form resolves the Authenticator from the container; an
        // AuthenticateMiddleware instance already holds its own.
        $requires = static fn (mixed $middleware): bool => $middleware instanceof ContainerMiddleware
            && $middleware->is(Middleware\AuthenticateMiddleware::class);
        $routes = [];
        foreach ($this->router->routes() as $route) {
            foreach ($route->middleware as $middleware) {
                if ($requires($middleware)) {
                    $routes[] = $route->method . ' ' . $route->path;
                    break;
                }
            }
        }
        $global = array_filter($this->middleware, $requires) !== [];
        if ($routes === [] && !$global) {
            return;
        }
        $where = $global ? 'The application middleware requires' : 'Routes ' . implode(', ', array_slice($routes, 0, 3))
            . (count($routes) > 3 ? ' and ' . (count($routes) - 3) . ' more' : '') . ' require';
        throw new \LogicException(
            "{$where} authentication, but no Nimbus\\Auth\\Authenticator is bound, so every request to them would fail. "
            . 'Bind one in a service provider (for example PersonalAccessTokenAuthenticator or JwtAuthenticator) before the application listens; '
            . 'see docs/nimbus/autenticacao.md.'
        );
    }

    private function assertMutable(): void
    {
        if ($this->frozen) {
            throw new \LogicException('Pam application configuration is frozen after it starts handling requests.');
        }
    }

    /**
     * @param callable|class-string|array{class-string, non-empty-string} $handler
     */
    private function registerRoute(string $method, string $path, callable|string|array $handler): PendingRoute
    {
        $this->assertMutable();
        // `products` and `/products` are the same route.
        if ($path !== '' && $path[0] !== '/') {
            $path = '/' . $path;
        }
        $route = $this->router->register($method, $path, $this->handlerResolver->resolve($handler));
        $route->sourceHandler = $handler;
        return new PendingRoute($this, $this->router, $route);
    }
}
