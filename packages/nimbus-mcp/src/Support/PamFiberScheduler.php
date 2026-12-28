<?php

declare(strict_types=1);

namespace Nimbus\Mcp\Support;

use Closure;
use Fiber;
use Mcp\Server\Exception\LogicException;
use Mcp\Server\Fiber\FiberSchedulerInterface;
use Mcp\Server\Fiber\FiberSettlement;
use Mcp\Server\Fiber\HandlerFibers;
use Mcp\Server\Suspension\NotificationSuspension;
use Mcp\Server\Suspension\RequestSuspension;
use Pam\Async\FiberContext;
use Pam\Async\Suspension;

/**
 * Lets MCP handlers wait on PAM's asynchronous I/O (Redis, sockets, delay()).
 *
 * The SDK runs every handler in a fiber of its own. In a fiber that is not the request's
 * root fiber, PAM's I/O waits by suspending with a {@see Suspension} (a timer) and expects
 * whoever resumes that fiber to honour it, as {@see \Pam\Async\Future} does. Without a
 * scheduler the SDK fails the request; and only the fiber that drives the handler can hand
 * the wait to the PAM server, without blocking the worker's other requests.
 *
 * {@see wrap()} runs the handler in an inner fiber, inside the SDK's handler fiber, so the
 * PAM suspension can be told apart from the server's: a server payload is passed on through
 * {@see HandlerFibers::suspend()}, a PAM suspension is recorded and passed on as is. The
 * SDK then calls {@see wait()} on the driving fiber, which suspends with the same
 * suspension (the PAM server, or the Future driving it, resumes it when the wait is over;
 * outside any fiber, as under `mcp:stdio`, it sleeps) and resumes the handler fiber with
 * the result, until the handler suspends for the server again or returns.
 *
 * {@see HandlerFibers::isAbandoned()} reads the fiber it is called in, so inside the inner
 * fiber it is false. The SDK abandons a handler fiber when driving it failed, and then
 * drops it: the inner fiber unwinds with it, its scope and context cleared.
 *
 * @internal
 */
final class PamFiberScheduler implements FiberSchedulerInterface
{
    /**
     * The handler fiber that has just suspended for PAM, with its suspension.
     *
     * @var Fiber<mixed, mixed, mixed, mixed>|null
     */
    private ?Fiber $waiting = null;

    private ?Suspension $suspension = null;

    /**
     * Wraps a handler, from the fiber that creates the handler fiber: the returned closure
     * runs inside the handler fiber and carries the creator's PAM fiber context.
     *
     * @param Closure(): mixed $handler
     *
     * @return Closure(): mixed
     */
    public function wrap(Closure $handler): Closure
    {
        $context = class_exists(FiberContext::class) ? FiberContext::snapshot() : null;

        return function () use ($handler, $context): mixed {
            $outer = Fiber::getCurrent();
            if ($outer === null) {
                // Not called by the SDK, which always starts handlers in a fiber.
                return $handler();
            }
            $inner = new Fiber(static function () use ($handler, $context): mixed {
                if ($context === null) {
                    return $handler();
                }
                FiberContext::replace($context);
                try {
                    return $handler();
                } finally {
                    FiberContext::clear();
                }
            });
            $suspended = $inner->start();
            while ($inner->isSuspended()) {
                try {
                    if ($suspended instanceof Suspension) {
                        $this->waiting = $outer;
                        $this->suspension = $suspended;
                        $value = Fiber::suspend($suspended);
                    } elseif ($suspended instanceof RequestSuspension || $suspended instanceof NotificationSuspension) {
                        // Parks the handler fiber, as the client gateway would have done in it.
                        $value = HandlerFibers::suspend($suspended);
                    } else {
                        $value = Fiber::suspend($suspended);
                    }
                } catch (\Throwable $error) {
                    $suspended = $inner->throw($error);
                    continue;
                }
                $suspended = $inner->resume($value);
            }

            return $inner->getReturn();
        };
    }

    public function wait(FiberSettlement $settlement): void
    {
        while (!$settlement->isSettled()) {
            $fiber = $this->waiting;
            $suspension = $this->suspension;
            $this->waiting = null;
            $this->suspension = null;
            if ($fiber === null || $suspension === null || !$fiber->isSuspended()) {
                throw new LogicException('A request handler suspended its fiber for something other than the MCP server or the PAM runtime.');
            }
            $fiber->resume($this->await($suspension));
        }
    }

    /** Waits like the handler fiber would have, from the fiber that drives it. */
    private function await(Suspension $suspension): mixed
    {
        if (Fiber::getCurrent() !== null) {
            return Fiber::suspend($suspension);
        }
        $seconds = $suspension->resumeAt - microtime(true);
        if ($seconds > 0 && is_finite($seconds)) {
            $micros = (int) ceil($seconds * 1_000_000);
            time_nanosleep(intdiv($micros, 1_000_000), $micros % 1_000_000 * 1000);
        }

        return null;
    }
}
