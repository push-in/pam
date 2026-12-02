<?php

declare(strict_types=1);

namespace Nimbus;

use Nimbus\App;
use Pam\Contracts\Http\MiddlewareInterface;

final readonly class PendingRoute
{
    public function __construct(
        private App $app,
        private Router $router,
        private Route $route,
    ) {
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function get(string $path, callable|string|array $handler): self
    {
        return $this->app->get($path, $handler);
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function post(string $path, callable|string|array $handler): self
    {
        return $this->app->post($path, $handler);
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function put(string $path, callable|string|array $handler): self
    {
        return $this->app->put($path, $handler);
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function patch(string $path, callable|string|array $handler): self
    {
        return $this->app->patch($path, $handler);
    }

    /** @param callable|class-string|array{class-string, non-empty-string} $handler */
    public function delete(string $path, callable|string|array $handler): self
    {
        return $this->app->delete($path, $handler);
    }

    /** @param array<string, mixed> $options */
    public function listen(int $port, string $host = '127.0.0.1', array $options = []): void
    {
        $this->app->listen($port, $host, $options);
    }

    public function name(string $name): self
    {
        $this->router->name($this->route, $name);
        return $this;
    }

    public function where(string $parameter, string|RouteConstraint $constraint): self
    {
        $this->router->constrain($this->route, $parameter, $constraint);
        return $this;
    }

    /**
     * @param MiddlewareInterface|callable|class-string<MiddlewareInterface>|non-empty-string $middleware
     *        A middleware, its class, Laravel's `throttle:name` / `throttle:3,1` alias or an
     *        alias registered with `App::aliasMiddleware()` (`role:admin`).
     */
    public function middleware(object|callable|string $middleware): self
    {
        if (is_string($middleware)) {
            if (str_starts_with($middleware, 'throttle:')) {
                $middleware = Middleware\ThrottleRequestsMiddleware::fromAlias($this->container(), $middleware);
            } else {
                $middleware = Routing\MiddlewareAliases::expand($this->container(), $middleware);
                if (is_string($middleware) && is_a($middleware, MiddlewareInterface::class, true)) {
                    $middleware = new ContainerMiddleware($this->container(), $middleware);
                } elseif (is_string($middleware) && !is_callable($middleware)) {
                    throw new \InvalidArgumentException("Route middleware {$middleware} is not a middleware class or alias.");
                }
            }
        }
        if (is_object($middleware) && !$middleware instanceof MiddlewareInterface && !method_exists($middleware, '__invoke')) {
            throw new \InvalidArgumentException('Route middleware must implement the PAM contract or be callable.');
        }
        $this->route->middleware[] = $middleware;
        return $this;
    }

    /** Requires an authenticated principal (the application binds `Auth\Authenticator`). */
    public function auth(): self
    {
        return $this->middleware(Middleware\AuthenticateMiddleware::class);
    }

    /**
     * Requires the ability through the `Auth\Gate` (token abilities when no rule is defined);
     * implies `auth()`. `$subject` names the route parameter (or entity class) checked by a policy:
     * `can('update', 'product')`.
     */
    public function can(string $ability, ?string $subject = null): self
    {
        if (!$this->authenticates()) {
            $this->auth();
        }
        return $this->middleware(new Middleware\AuthorizeMiddleware($this->container(), $ability, $subject));
    }

    /** Requires a URL signed by `Security\UrlSigner` (APP_KEY) that has not expired. */
    public function signed(): self
    {
        return $this->middleware(Middleware\ValidateSignatureMiddleware::class);
    }

    /** Applies the named limiter registered with `RateLimiter::for()` (Laravel `throttle:name`). */
    public function rateLimit(string $limiter): self
    {
        return $this->middleware(Middleware\ThrottleRequestsMiddleware::named($this->container(), $limiter));
    }

    /**
     * `$maxAttempts` requests per `$decayMinutes` per principal or client IP (Laravel `throttle:3,1`).
     */
    public function throttle(int $maxAttempts, int $decayMinutes = 1): self
    {
        return $this->middleware(Middleware\ThrottleRequestsMiddleware::perMinutes($this->container(), $maxAttempts, $decayMinutes));
    }

    private function authenticates(): bool
    {
        foreach ($this->route->middleware as $middleware) {
            if ($middleware instanceof ContainerMiddleware && $middleware->is(Middleware\AuthenticateMiddleware::class)) {
                return true;
            }
        }
        return false;
    }

    private function container(): \Nimbus\Container\Container
    {
        return $this->app->container();
    }

    public function definition(): Route
    {
        return $this->route;
    }

    public function summary(string $summary): self
    {
        if ($summary === '') {
            throw new \InvalidArgumentException('Route summary cannot be empty.');
        }
        $this->route->summary = $summary;
        return $this;
    }

    /** @param list<string> $tags */
    public function tags(array $tags): self
    {
        if ($tags === [] || array_filter($tags, static fn (string $tag): bool => $tag === '') !== []) {
            throw new \InvalidArgumentException('Route tags must be non-empty strings.');
        }
        $this->route->tags = array_values(array_unique($tags));
        return $this;
    }

    /** @param class-string $request */
    public function input(string $request): self
    {
        if (!class_exists($request)) {
            throw new \InvalidArgumentException("Input class {$request} does not exist.");
        }
        $this->route->input = $request;
        return $this;
    }

    /** @param class-string $resource */
    public function output(string $resource): self
    {
        if (!class_exists($resource)) {
            throw new \InvalidArgumentException("Output class {$resource} does not exist.");
        }
        $this->route->output = $resource;
        return $this;
    }
}
