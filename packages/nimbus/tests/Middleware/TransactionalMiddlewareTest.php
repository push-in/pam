<?php

declare(strict_types=1);

namespace Nimbus\Tests\Middleware;

use Nimbus\Middleware\TransactionalMiddleware;
use Nimbus\Transactions\TransactionManager;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TransactionalMiddleware::class)]
final class TransactionalMiddlewareTest extends TestCase
{
    public function testTheHandlerRunsInsideTheTransaction(): void
    {
        $transactions = new RecordingTransactionManager();
        $expected = (new Response())->status(201);
        $handler = new readonly class ($transactions, $expected) implements RequestHandlerInterface {
            public function __construct(private RecordingTransactionManager $transactions, private Response $expected)
            {
            }

            public function handle(Request $request, Response $response): Response
            {
                $this->transactions->events[] = 'handler (depth ' . $this->transactions->depth . ')';
                return $this->expected;
            }
        };

        $result = (new TransactionalMiddleware($transactions))
            ->process(new Request('POST', '/orders', [], [], '{}'), new Response(), $handler);

        self::assertSame($expected, $result);
        self::assertSame(['begin', 'handler (depth 1)', 'commit'], $transactions->events);
    }

    public function testAHandlerExceptionLeavesTheTransactionUncommitted(): void
    {
        $transactions = new RecordingTransactionManager();
        $handler = new class implements RequestHandlerInterface {
            public function handle(Request $request, Response $response): Response
            {
                throw new \DomainException('out of stock');
            }
        };

        try {
            (new TransactionalMiddleware($transactions))
                ->process(new Request('POST', '/orders', [], [], '{}'), new Response(), $handler);
            self::fail('The handler exception must reach the caller.');
        } catch (\DomainException $exception) {
            self::assertSame('out of stock', $exception->getMessage());
        }
        self::assertSame(['begin', 'rollback'], $transactions->events);
    }

    public function testAManagerThatDropsTheResponseIsRefused(): void
    {
        $transactions = new class implements TransactionManager {
            public function transaction(callable $operation): mixed
            {
                $operation();
                return null;
            }
        };
        $handler = new class implements RequestHandlerInterface {
            public function handle(Request $request, Response $response): Response
            {
                return $response;
            }
        };

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Transaction manager must preserve the response result.');

        (new TransactionalMiddleware($transactions))
            ->process(new Request('GET', '/orders', [], [], ''), new Response(), $handler);
    }
}

/** Records begin/commit/rollback around the operation, like a database transaction. */
final class RecordingTransactionManager implements TransactionManager
{
    /** @var list<string> */
    public array $events = [];

    public int $depth = 0;

    public function transaction(callable $operation): mixed
    {
        $this->events[] = 'begin';
        $this->depth++;
        try {
            $result = $operation();
        } catch (\Throwable $exception) {
            $this->events[] = 'rollback';
            throw $exception;
        } finally {
            $this->depth--;
        }
        $this->events[] = 'commit';
        return $result;
    }
}
