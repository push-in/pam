<?php

declare(strict_types=1);

namespace Nimbus\Container;

use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Routing\RouteBindable;

final class Container
{
    /** @var array<class-string|string, Binding> */
    private array $bindings = [];

    /** @var array<class-string|string, mixed> */
    private array $singletons = [];

    /** @var \WeakMap<object, array<class-string|string, mixed>> */
    private \WeakMap $fiberScopes;

    /** @var array<class-string|string, mixed>|null */
    private ?array $mainScope = null;

    /** @var array<class-string, \Closure(string, Container): object> */
    private array $routeBindings = [];

    /** @var array<class-string<\BackedEnum>, bool> whether each route-bound enum is int-backed, read once */
    private array $intBackedEnums = [];

    /**
     * Parameter plans compiled once per worker: reflection never runs on the request path.
     *
     * @var array<string, list<ParameterPlan>>
     */
    private array $plans = [];

    /** @var array<string, bool> whether each class an optional parameter names can be built, read once */
    private array $instantiable = [];

    /** @var \WeakMap<\Closure, list<ParameterPlan>> */
    private \WeakMap $closurePlans;

    public function __construct()
    {
        $this->fiberScopes = new \WeakMap();
        $this->closurePlans = new \WeakMap();
    }

    /** @param class-string $class @param callable(string, Container): object $resolver */
    public function bindRoute(string $class, callable $resolver): self
    {
        $this->routeBindings[$class] = \Closure::fromCallable($resolver);
        return $this;
    }

    /**
     * Resolves a route parameter value into an instance of the class through `bindRoute()` or
     * `RouteBindable`, as handlers receive it; used by `can($ability, 'product')` routes.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function resolveRouteBinding(string $class, string $value): object
    {
        return $this->bindRouteValue($class, $value, $class);
    }

    /** @param class-string|string $id */
    public function bind(string $id, callable|string|null $factory = null): self
    {
        return $this->register($id, $factory, BindingLifetime::Transient);
    }

    /** @param class-string|string $id */
    public function singleton(string $id, callable|string|null $factory = null): self
    {
        return $this->register($id, $factory, BindingLifetime::Singleton);
    }

    /** @param class-string|string $id */
    public function scoped(string $id, callable|string|null $factory = null): self
    {
        return $this->register($id, $factory, BindingLifetime::Scoped);
    }

    /** Whether the entry is bound, registered as an instance or set in the current scope. */
    public function has(string $id): bool
    {
        if (isset($this->bindings[$id]) || array_key_exists($id, $this->singletons)) {
            return true;
        }
        $scope = $this->currentScope();
        return $scope !== null && array_key_exists($id, $scope);
    }

    public function instance(string $id, mixed $instance): self
    {
        $this->singletons[$id] = $instance;
        return $this;
    }

    public function scopedInstance(string $id, mixed $instance): self
    {
        $scope = $this->currentScope();
        if ($scope === null) {
            throw new \LogicException("Scoped entry {$id} cannot be registered outside a request scope.");
        }
        $scope[$id] = $instance;
        $this->replaceCurrentScope($scope);
        return $this;
    }

    public function scopedValue(string $id): mixed
    {
        return $this->currentScope()[$id] ?? null;
    }

    /** @return array{state: int, scopedEntries: int, singletonEntries: int, bindings: int} */
    public function diagnostics(): array
    {
        $scope = $this->currentScope();
        return [
            'state' => ($scope !== null ? ContainerState::RequestActive : ContainerState::Idle)->value,
            'scopedEntries' => count($scope ?? []),
            'singletonEntries' => count($this->singletons),
            'bindings' => count($this->bindings),
        ];
    }

    /** @param array<class-string|string, mixed> $entries scoped entries the scope starts with */
    public function beginScope(array $entries = []): void
    {
        if ($this->currentScope() !== null) {
            throw new \LogicException('A Nimbus container scope is already active.');
        }
        $this->replaceCurrentScope($entries);
    }

    public function endScope(): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            $this->mainScope = null;
            return;
        }
        unset($this->fiberScopes[$fiber]);
    }

    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->singletons)) {
            return $this->singletons[$id];
        }
        $scope = $this->currentScope();
        if ($scope !== null && array_key_exists($id, $scope)) {
            return $scope[$id];
        }

        $binding = $this->bindings[$id] ?? null;
        if ($binding === null) {
            if (!class_exists($id)) {
                throw new \RuntimeException("Container entry {$id} is not bound and is not a class.");
            }
            return $this->build($id);
        }

        $value = ($binding->factory)($this);
        if ($binding->lifetime === BindingLifetime::Singleton) {
            $this->singletons[$id] = $value;
        } elseif ($binding->lifetime === BindingLifetime::Scoped) {
            if ($scope === null) {
                throw new \LogicException("Scoped entry {$id} was resolved outside a request scope.");
            }
            $scope[$id] = $value;
            $this->replaceCurrentScope($scope);
        }
        return $value;
    }

    /**
     * @param array{object, string} $callable
     * @param array<string, mixed> $named
     * @param list<mixed> $provided
     */
    public function call(array $callable, array $named = [], array $provided = []): mixed
    {
        [$object, $method] = $callable;
        $key = $object::class . '::' . $method;
        $plan = $this->plans[$key] ??= ParameterPlan::compile(
            (new \ReflectionMethod($object, $method))->getParameters(),
        );
        return $object->{$method}(...$this->resolveParameters($plan, $named, $provided));
    }

    /**
     * Calls a closure, injecting route parameters by name, the provided objects by type
     * and everything else from the container.
     *
     * @param array<string, mixed> $named
     * @param list<mixed> $provided
     */
    public function callFunction(\Closure $function, array $named = [], array $provided = []): mixed
    {
        $plan = $this->closurePlans[$function] ??= ParameterPlan::compile(
            (new \ReflectionFunction($function))->getParameters(),
        );
        return $function(...$this->resolveParameters($plan, $named, $provided));
    }

    /** @param class-string $class */
    private function build(string $class): object
    {
        $plan = $this->plans[$class] ??= self::constructorPlan($class);
        return $plan === [] ? new $class() : new $class(...$this->resolveParameters($plan));
    }

    /**
     * @param class-string $class
     * @return list<ParameterPlan>
     */
    private static function constructorPlan(string $class): array
    {
        $reflection = new \ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            throw new \RuntimeException("Container entry {$class} is not instantiable.");
        }
        return ParameterPlan::compile($reflection->getConstructor()?->getParameters() ?? []);
    }

    /**
     * @param list<ParameterPlan> $parameters
     * @param array<string, mixed> $named
     * @param list<mixed> $provided
     * @return list<mixed>
     */
    private function resolveParameters(array $parameters, array $named = [], array $provided = []): array
    {
        $arguments = [];
        $scope = null;
        foreach ($parameters as $parameter) {
            if (array_key_exists($parameter->name, $named)) {
                $value = $named[$parameter->name];
                $class = $parameter->class;
                if ($class !== null) {
                    // An instance a middleware put in the request scope (RequestContext::put())
                    // wins over the route segment of the same name.
                    $scope ??= $this->currentScope() ?? [];
                    if (isset($scope[$class]) && $scope[$class] instanceof $class) {
                        $arguments[] = $scope[$class];
                        continue;
                    }
                    $arguments[] = $this->bindRouteValue($class, $value, $parameter->name);
                } elseif ($parameter->scalar !== null && is_string($value)) {
                    $arguments[] = self::routeScalar($parameter->scalar, $value, $parameter->name);
                } else {
                    $arguments[] = $value;
                }
                continue;
            }
            if ($parameter->class !== null) {
                $class = $parameter->class;
                $matched = null;
                foreach ($provided as $candidate) {
                    if ($candidate instanceof $class) {
                        $matched = $candidate;
                        break;
                    }
                }
                $optional = $parameter->hasDefault || $parameter->nullable;
                if ($matched === null && $optional && !$this->resolvable($class)) {
                    // An optional dependency nothing provides (`?Tenant $tenant = null` on a route
                    // without a tenant, `?LoggerInterface $logger = null` with no logger bound)
                    // takes its default, as in PHP-DI and Laravel's container.
                    $arguments[] = $parameter->hasDefault ? $parameter->defaultValue() : null;
                    continue;
                }
                $arguments[] = $matched ?? $this->get($class);
                continue;
            }
            if ($parameter->hasDefault) {
                $arguments[] = $parameter->defaultValue();
                continue;
            }
            if ($parameter->nullable) {
                $arguments[] = null;
                continue;
            }
            throw new \RuntimeException(self::unresolvableParameter($parameter));
        }
        return $arguments;
    }

    /**
     * Whether `get()` has something to return for the class: an entry bound, registered or in
     * the current scope, or a class it can build. A class that is resolvable but fails while
     * being built still throws; only a missing entry falls back to the parameter's default.
     */
    private function resolvable(string $class): bool
    {
        if ($this->has($class)) {
            return true;
        }
        return $this->instantiable[$class]
            ??= class_exists($class) && (new \ReflectionClass($class))->isInstantiable();
    }

    private static function unresolvableParameter(ParameterPlan $parameter): string
    {
        $message = "Unable to resolve parameter \${$parameter->name} for {$parameter->function}()";
        if (str_ends_with($parameter->function, '::__construct')) {
            $class = substr($parameter->function, 0, -strlen('::__construct'));
            $hint = class_exists($class) ? ((new \ReflectionClass($class))->getAttributes(Unresolved::class)[0] ?? null) : null;
            // Usually a package class whose service provider is not registered (or not booted yet).
            $message .= $hint !== null
                ? ': ' . $hint->newInstance()->hint
                : ": bind {$class} in the container, or register and boot the service provider that binds it";
        }
        return $message . '.';
    }

    private function register(
        string $id,
        callable|string|null $factory,
        BindingLifetime $lifetime,
    ): self {
        $resolver = match (true) {
            $factory === null => static function (self $container) use ($id): mixed {
                if (!class_exists($id)) {
                    throw new \RuntimeException("Container entry {$id} is not a class.");
                }
                return $container->build($id);
            },
            is_string($factory) => static fn (self $container): mixed => $container->get($factory),
            default => $factory,
        };
        $this->bindings[$id] = new Binding($resolver, $lifetime);
        unset($this->singletons[$id]);
        $scope = $this->currentScope();
        if ($scope !== null) {
            unset($scope[$id]);
            $this->replaceCurrentScope($scope);
        }
        return $this;
    }

    /** @return array<class-string|string, mixed>|null */
    private function currentScope(): ?array
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            return $this->mainScope;
        }
        return $this->fiberScopes[$fiber] ?? null;
    }

    /** @param array<class-string|string, mixed> $scope */
    private function replaceCurrentScope(array $scope): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            $this->mainScope = $scope;
            return;
        }
        $this->fiberScopes[$fiber] = $scope;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function bindRouteValue(string $class, mixed $value, string $parameter): object
    {
        $resolver = $this->routeBindings[$class] ?? null;
        if ($resolver !== null) {
            $resolved = $resolver(self::routeValue($value), $this);
        } elseif (is_a($class, RouteBindable::class, true)) {
            $resolved = $class::resolveRouteBinding(self::routeValue($value));
        } elseif (is_a($class, \BackedEnum::class, true)) {
            $resolved = $this->routeEnum($class, self::routeValue($value), $parameter);
        } else {
            throw new \RuntimeException(
                "Route parameter {$parameter} cannot resolve {$class}; register bindRoute() or implement RouteBindable.",
            );
        }
        if (!$resolved instanceof $class) {
            throw new \UnexpectedValueException("Route binding for {$class} returned another type.");
        }
        return $resolved;
    }

    /**
     * A segment converts only when it is exactly what the type accepts. An `int` must be in its
     * canonical form (`42`, `-7`, `0`): `+42`, `-0` or `042` would let several URLs name the same
     * id while `can()` with a parameter name still sees the raw segment. A `float` or `bool`
     * follows `FILTER_VALIDATE_FLOAT` or `FILTER_VALIDATE_BOOL`, without the surrounding
     * whitespace those filters would trim. Anything else is a URL that names nothing, so 404.
     */
    private static function routeScalar(string $type, string $value, string $parameter): int|float|bool
    {
        return self::scalarSegment($type, $value)
            ?? throw self::routeNotFound("Route parameter {$parameter} is not a valid {$type}.");
    }

    private static function scalarSegment(string $type, string $value): int|float|bool|null
    {
        if ($type === 'int') {
            return (string) ($integer = (int) $value) === $value ? $integer : null;
        }
        if ($value === '' || trim($value) !== $value) {
            return null;
        }
        return match ($type) {
            'float' => filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE),
            default => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
        };
    }

    /** @param class-string<\BackedEnum> $class */
    private function routeEnum(string $class, string $value, string $parameter): \BackedEnum
    {
        $intBacked = $this->intBackedEnums[$class]
            ??= (string) (new \ReflectionEnum($class))->getBackingType() === 'int';
        $backing = $intBacked ? self::scalarSegment('int', $value) : $value;
        return (is_int($backing) || is_string($backing) ? $class::tryFrom($backing) : null)
            ?? throw self::routeNotFound("Route parameter {$parameter} is not one of its values.");
    }

    private static function routeNotFound(string $message): HttpException
    {
        return new HttpException(404, ProblemCode::NotFound, $message);
    }

    private static function routeValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || is_bool($value) || $value instanceof \Stringable) {
            return (string) $value;
        }
        throw new \UnexpectedValueException('Route binding values must be scalar or stringable.');
    }
}
