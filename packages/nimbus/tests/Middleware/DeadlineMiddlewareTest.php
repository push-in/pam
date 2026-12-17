<?php

declare(strict_types=1);

namespace Nimbus\Tests\Middleware;

use Nimbus\Container\Container;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Middleware\DeadlineMiddleware;
use Nimbus\Runtime\Deadline;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeadlineMiddleware::class)]
#[CoversClass(Deadline::class)]
final class DeadlineMiddlewareTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        $this->container = new Container();
        $this->container->beginScope();
    }

    protected function tearDown(): void
    {
        $this->container->endScope();
    }

    /** @return iterable<string, array{float}> */
    public static function nonPositiveSeconds(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-1.0];
    }

    #[DataProvider('nonPositiveSeconds')]
    public function testTheTimeoutMustBePositive(float $seconds): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Request timeout must be positive.');

        new DeadlineMiddleware($this->container, $seconds);
    }

    public function testTheHandlerResolvesTheRequestDeadlineFromTheContainer(): void
    {
        $container = $this->container;
        $seen = [];
        $handler = self::handler(static function () use ($container, &$seen): Response {
            $seen[] = $container->get(Deadline::class);
            $seen[] = $container->get(Deadline::class);
            return new Response();
        });

        (new DeadlineMiddleware($container, 30.0))->process(self::request(), new Response(), $handler);

        self::assertCount(2, $seen);
        self::assertInstanceOf(Deadline::class, $seen[0]);
        self::assertSame($seen[0], $seen[1], 'one deadline per request');
        self::assertFalse($seen[0]->expired());
    }

    public function testEachRequestGetsAFreshDeadline(): void
    {
        $container = $this->container;
        $seen = [];
        $handler = self::handler(static function () use ($container, &$seen): Response {
            $seen[] = $container->get(Deadline::class);
            return new Response();
        });
        $middleware = new DeadlineMiddleware($container, 30.0);

        $middleware->process(self::request(), new Response(), $handler);
        $middleware->process(self::request(), new Response(), $handler);

        self::assertNotSame($seen[0], $seen[1]);
    }

    public function testAHandlerThatFinishesAfterTheDeadlineGetsA504(): void
    {
        $handler = self::handler(static function (): Response {
            usleep(20_000);
            return new Response();
        });

        try {
            (new DeadlineMiddleware($this->container, 0.005))->process(self::request(), new Response(), $handler);
            self::fail('A late handler must not return its response.');
        } catch (HttpException $exception) {
            self::assertSame(504, $exception->status);
            self::assertSame(ProblemCode::Timeout, $exception->problemCode);
            self::assertSame('Request deadline exceeded.', $exception->getMessage());
        }
    }

    public function testAHandlerThatFinishesInTimeReturnsItsResponseUnchanged(): void
    {
        $expected = (new Response())->status(201)->header('X-Handler', 'yes');
        $handler = self::handler(static fn (): Response => $expected);

        $result = (new DeadlineMiddleware($this->container, 30.0))->process(self::request(), new Response(), $handler);

        self::assertSame($expected, $result);
    }

    private static function request(): Request
    {
        return new Request('GET', '/reports', [], [], '');
    }

    /** @param \Closure(Request, Response): Response $handle */
    private static function handler(\Closure $handle): RequestHandlerInterface
    {
        return new readonly class ($handle) implements RequestHandlerInterface {
            /** @param \Closure(Request, Response): Response $handle */
            public function __construct(private \Closure $handle)
            {
            }

            public function handle(Request $request, Response $response): Response
            {
                return ($this->handle)($request, $response);
            }
        };
    }
}
