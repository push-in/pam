<?php

declare(strict_types=1);

namespace Nimbus\Tests\Container;

use Nimbus\Container\Container;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Container::class)]
final class RouteScalarBindingTest extends TestCase
{
    /** @return iterable<string, array{string, string, int|float|bool|null}> null = 404 */
    public static function segments(): iterable
    {
        yield 'int' => ['int', '42', 42];
        yield 'negative int' => ['int', '-7', -7];
        yield 'zero' => ['int', '0', 0];
        yield 'PHP_INT_MIN' => ['int', (string) PHP_INT_MIN, PHP_INT_MIN];
        yield 'int with a plus sign' => ['int', '+42', null];
        yield 'plus zero' => ['int', '+0', null];
        yield 'minus zero' => ['int', '-0', null];
        yield 'int with leading zeros after the sign' => ['int', '-007', null];
        yield 'int with a leading zero' => ['int', '042', null];
        yield 'int in exponent form' => ['int', '1e3', null];
        yield 'hexadecimal int' => ['int', '0x1A', null];
        yield 'int past PHP_INT_MAX' => ['int', '99999999999999999999', null];
        yield 'int with leading whitespace' => ['int', ' 42', null];
        yield 'int with a trailing newline' => ['int', "42\n", null];
        yield 'empty int' => ['int', '', null];
        yield 'word as int' => ['int', 'abc', null];
        yield 'float' => ['float', '1.5', 1.5];
        yield 'float in exponent form' => ['float', '1e3', 1000.0];
        yield 'integral float' => ['float', '42', 42.0];
        yield 'float with a comma' => ['float', '1,5', null];
        yield 'INF as float' => ['float', 'INF', null];
        yield 'bool true' => ['bool', 'true', true];
        yield 'bool 1' => ['bool', '1', true];
        yield 'bool off' => ['bool', 'off', false];
        yield 'bool 0' => ['bool', '0', false];
        yield 'bool maybe' => ['bool', 'maybe', null];
    }

    #[DataProvider('segments')]
    public function testScalarParametersConvertTheSegmentOrAnswerNotFound(
        string $type,
        string $segment,
        int|float|bool|null $expected,
    ): void {
        $container = new Container();
        $target = new ScalarActions();

        try {
            $value = $container->call([$target, $type], ['value' => $segment]);
        } catch (HttpException $exception) {
            self::assertNull($expected, "{$type} rejected " . json_encode($segment));
            self::assertSame(404, $exception->status);
            self::assertSame(ProblemCode::NotFound, $exception->problemCode);
            self::assertSame("Route parameter value is not a valid {$type}.", $exception->getMessage());
            return;
        }

        self::assertNotNull($expected, "{$type} accepted " . json_encode($segment));
        self::assertSame($expected, $value);
    }

    public function testStringMixedAndUnionParametersStillReceiveTheSegment(): void
    {
        $container = new Container();
        $target = new ScalarActions();

        self::assertSame('042', $container->call([$target, 'string'], ['value' => '042']));
        self::assertSame('042', $container->call([$target, 'mixed'], ['value' => '042']));
        self::assertSame('042', $container->call([$target, 'union'], ['value' => '042']));
    }

    public function testNullableScalarsConvertAndValuesThatAreAlreadyTypedPassThrough(): void
    {
        $container = new Container();
        $target = new ScalarActions();

        self::assertSame(42, $container->call([$target, 'nullableInt'], ['value' => '42']));
        self::assertNull($container->call([$target, 'nullableInt']));
        self::assertSame(7, $container->call([$target, 'int'], ['value' => 7]));
    }

    public function testClosuresConvertTheirScalarParametersToo(): void
    {
        $container = new Container();

        self::assertSame(42, $container->callFunction(static fn (int $id): int => $id, ['id' => '42']));
        $this->expectException(HttpException::class);
        $container->callFunction(static fn (int $id): int => $id, ['id' => 'abc']);
    }

    public function testBackedEnumsResolveByTheirValue(): void
    {
        $container = new Container();
        $target = new ScalarActions();

        self::assertSame(Priority::High, $container->call([$target, 'priority'], ['value' => '3']));
        self::assertSame(Color::Red, $container->call([$target, 'color'], ['value' => 'red']));
        self::assertSame(Priority::High, $container->resolveRouteBinding(Priority::class, '3'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function unknownEnumSegments(): iterable
    {
        yield 'int-backed, unknown value' => ['priority', '2'];
        yield 'int-backed, not an int' => ['priority', 'high'];
        yield 'int-backed, leading zero' => ['priority', '03'];
        yield 'int-backed, plus sign' => ['priority', '+3'];
        yield 'string-backed, unknown value' => ['color', 'blue'];
        yield 'string-backed, other case' => ['color', 'RED'];
    }

    #[DataProvider('unknownEnumSegments')]
    public function testAnUnknownEnumValueAnswersNotFound(string $action, string $segment): void
    {
        $container = new Container();

        try {
            $container->call([new ScalarActions(), $action], ['value' => $segment]);
            self::fail("{$action} accepted {$segment}.");
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->status);
            self::assertSame('Route parameter value is not one of its values.', $exception->getMessage());
        }
    }

    public function testAnExplicitBindingStillWinsOverTheEnumValue(): void
    {
        $container = new Container();
        $container->bindRoute(Color::class, static fn (string $value): Color => Color::from(strtolower($value)));

        self::assertSame(Color::Red, $container->call([new ScalarActions(), 'color'], ['value' => 'RED']));
    }

    public function testParametersOutsideTheRouteAreNotConverted(): void
    {
        $container = new Container();

        self::assertSame(5, $container->call([new ScalarActions(), 'withDefault']));
    }
}

enum Priority: int
{
    case Low = 1;
    case High = 3;
}

enum Color: string
{
    case Red = 'red';
}

final class ScalarActions
{
    public function int(int $value): int
    {
        return $value;
    }

    public function float(float $value): float
    {
        return $value;
    }

    public function bool(bool $value): bool
    {
        return $value;
    }

    public function string(string $value): string
    {
        return $value;
    }

    public function mixed(mixed $value): mixed
    {
        return $value;
    }

    public function union(int|string $value): int|string
    {
        return $value;
    }

    public function nullableInt(?int $value = null): ?int
    {
        return $value;
    }

    public function withDefault(int $value = 5): int
    {
        return $value;
    }

    public function priority(Priority $value): Priority
    {
        return $value;
    }

    public function color(Color $value): Color
    {
        return $value;
    }
}
