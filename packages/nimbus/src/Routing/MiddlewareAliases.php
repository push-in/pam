<?php

declare(strict_types=1);

namespace Nimbus\Routing;

use Nimbus\Container\Container;
use Pam\Contracts\Http\MiddlewareInterface;

/**
 * Route middleware aliases of one application container, such as the `role:admin` and
 * `permission:posts.edit` of pushinbr/nimbus-permission. `->middleware('name:a,b')` on a
 * route or group calls the alias factory with the container and `['a', 'b']`; a bare
 * `'name'` passes no arguments. Register aliases at boot with `App::aliasMiddleware()`.
 * `throttle` stays the built-in alias.
 */
final class MiddlewareAliases
{
    /** @var array<string, \Closure(Container, list<string>): (MiddlewareInterface|callable)> */
    private array $aliases = [];

    /** The registry bound in the container, binding an empty one on first use. */
    public static function of(Container $container): self
    {
        if ($container->has(self::class)) {
            $aliases = $container->get(self::class);
            if ($aliases instanceof self) {
                return $aliases;
            }
        }
        $aliases = new self();
        $container->instance(self::class, $aliases);
        return $aliases;
    }

    /** @param \Closure(Container, list<string>): (MiddlewareInterface|callable) $factory */
    public function alias(string $name, \Closure $factory): self
    {
        if (preg_match('/^[a-z][a-z0-9_.-]*$/D', $name) !== 1 || $name === 'throttle') {
            throw new \InvalidArgumentException("Invalid middleware alias {$name}.");
        }
        $this->aliases[$name] = $factory;
        return $this;
    }

    public function has(string $name): bool
    {
        return isset($this->aliases[$name]);
    }

    /**
     * The middleware for `name` or `name:a,b`, or null when `name` is not an alias.
     *
     * @return MiddlewareInterface|callable|null
     */
    public function resolve(Container $container, string $middleware): mixed
    {
        [$name, $arguments] = str_contains($middleware, ':')
            ? explode(':', $middleware, 2)
            : [$middleware, ''];
        $factory = $this->aliases[$name] ?? null;
        if ($factory === null) {
            return null;
        }
        $list = $arguments === '' ? [] : array_values(array_filter(
            array_map('trim', explode(',', $arguments)),
            static fn (string $argument): bool => $argument !== '',
        ));
        return $factory($container, $list);
    }

    /**
     * Resolves `$middleware` when the container's registry has its alias, or returns it as given.
     *
     * @return MiddlewareInterface|callable|string
     */
    public static function expand(Container $container, string $middleware): mixed
    {
        if (!$container->has(self::class)) {
            return $middleware;
        }
        return self::of($container)->resolve($container, $middleware) ?? $middleware;
    }
}
