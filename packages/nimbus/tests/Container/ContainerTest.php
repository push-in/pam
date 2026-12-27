<?php

declare(strict_types=1);

namespace Nimbus\Tests\Container;

use Nimbus\Container\Container;
use Nimbus\Container\Unresolved;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Container::class)]
final class ContainerTest extends TestCase
{
    public function testItAutowiresConstructorDependencies(): void
    {
        $container = new Container();

        self::assertInstanceOf(DependentService::class, $container->get(DependentService::class));
    }

    public function testScopedBindingsAreReusedAndThenDiscarded(): void
    {
        $container = new Container();
        $container->scoped(ScopedValue::class);

        $container->beginScope();
        $first = $container->get(ScopedValue::class);
        self::assertSame($first, $container->get(ScopedValue::class));
        $container->endScope();

        $container->beginScope();
        self::assertNotSame($first, $container->get(ScopedValue::class));
        $container->endScope();
    }

    public function testScopedBindingsCannotResolveOutsideARequest(): void
    {
        $container = new Container();
        $container->scoped(ScopedValue::class);

        $this->expectException(\LogicException::class);
        $container->get(ScopedValue::class);
    }

    public function testConcurrentFibersKeepIndependentRequestScopes(): void
    {
        $container = new Container();
        $container->scoped(ScopedValue::class);

        $request = static function () use ($container): void {
            $container->beginScope();
            $value = $container->get(ScopedValue::class);
            \Fiber::suspend($value);
            self::assertSame($value, $container->get(ScopedValue::class));
            $container->endScope();
        };

        $first = new \Fiber($request);
        $second = new \Fiber($request);
        $firstValue = $first->start();
        $secondValue = $second->start();

        self::assertInstanceOf(ScopedValue::class, $firstValue);
        self::assertInstanceOf(ScopedValue::class, $secondValue);
        self::assertNotSame($firstValue, $secondValue);

        $first->resume();
        $second->resume();
    }

    /** Board #814: the error names the class the container was building, not only `__construct()`. */
    public function testAnUnresolvableParameterNamesItsClass(): void
    {
        try {
            (new Container())->get(NeedsAName::class);
            self::fail('A string parameter without a default cannot be resolved.');
        } catch (\RuntimeException $error) {
            self::assertSame(
                'Unable to resolve parameter $name for ' . NeedsAName::class . '::__construct(): bind '
                    . NeedsAName::class . ' in the container, or register and boot the service provider that binds it.',
                $error->getMessage(),
            );
        }
    }

    /** Board #1303: a class can say how the application gets one, in place of the generic hint. */
    public function testAnUnresolvedAttributeReplacesTheGenericHint(): void
    {
        $this->expectExceptionMessage('Unable to resolve parameter $directory for ' . NeedsADirectory::class . '::__construct(): pass directory: to the provider.');
        (new Container())->get(NeedsADirectory::class);
    }

    public function testAnUnresolvableClosureParameterKeepsTheShortMessage(): void
    {
        $this->expectExceptionMessage('Unable to resolve parameter $name for {closure');
        (new Container())->callFunction(static fn (string $name): string => $name);
    }
}

final class Dependency
{
}

final readonly class DependentService
{
    public function __construct(public Dependency $dependency)
    {
    }
}

final class ScopedValue
{
}

final class NeedsAName
{
    public function __construct(public readonly string $name)
    {
    }
}

#[Unresolved('pass directory: to the provider')]
final class NeedsADirectory
{
    public function __construct(public readonly string $directory)
    {
    }
}
