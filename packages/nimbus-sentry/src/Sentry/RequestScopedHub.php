<?php

declare(strict_types=1);

namespace Nimbus\Sentry;

use Sentry\Breadcrumb;
use Sentry\CheckInStatus;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\EventId;
use Sentry\Integration\IntegrationInterface;
use Sentry\MonitorConfig;
use Sentry\Severity;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Sentry\Tracing\Span;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;

/**
 * The hub `SentrySdk` hands out while a `SentryReporter` is installed: each
 * request gets its own hub, so what one request puts in the scope (user, tags,
 * breadcrumbs) never reaches another one, even while both are in flight in the
 * same worker (push-in/pam-team#432).
 *
 * A PAM worker runs each request in its own Fiber and suspends it on I/O, so
 * "the current request" is the current Fiber. The hub of a request is found by
 * its Fiber; Fibers the request starts with `Pam\Async\async()` inherit it
 * through `Pam\Async\FiberContext`. Code outside any request (boot, CLI, queue
 * workers) uses the hub that was current when the reporter was built.
 *
 * Every request starts from the worker's scope as boot left it, taken when the
 * first request starts. Code that runs while requests are in flight but outside
 * their Fibers (a Fiber of its own, an event loop callback) writes to the
 * worker's hub: that reaches no request, and the worker's hub goes back to the
 * boot scope whenever no request is in flight.
 *
 * @internal Built and installed by SentryReporter.
 */
final class RequestScopedHub implements HubInterface
{
    private const string CONTEXT_KEY = 'nimbus.sentry.hub';

    /** @var \WeakMap<object, RequestHub> Keyed by the Fiber of each request. */
    private \WeakMap $requests;

    /** A request served outside any Fiber (tests, a synchronous server). */
    private ?RequestHub $mainRequest = null;

    /** The worker's scope when the first request began (boot done). */
    private ?Scope $baseline = null;

    public function __construct(private HubInterface $worker)
    {
        $this->requests = new \WeakMap();
    }

    /** Wraps the current hub of `SentrySdk` and installs the wrapper, once. */
    public static function install(): self
    {
        $current = \Sentry\SentrySdk::getCurrentHub();
        if ($current instanceof self) {
            return $current;
        }
        $hub = new self($current);
        \Sentry\SentrySdk::setCurrentHub($hub);
        return $hub;
    }

    /**
     * Opens the hub of the request running in the current Fiber, from a copy of
     * the worker's scope. Nested calls for the same request share its hub.
     */
    public function begin(): void
    {
        $fiber = \Fiber::getCurrent();
        $request = $fiber === null ? $this->mainRequest : ($this->requests[$fiber] ?? null);
        if ($request !== null) {
            ++$request->depth;
            return;
        }
        $this->baseline ??= self::copyScope($this->worker);
        $request = new RequestHub(new Hub($this->worker->getClient(), clone $this->baseline));
        if ($fiber === null) {
            $this->mainRequest = $request;
            return;
        }
        $this->requests[$fiber] = $request;
        if (class_exists(\Pam\Async\FiberContext::class)) {
            \Pam\Async\FiberContext::set(self::CONTEXT_KEY, $request->hub);
        }
    }

    /** Drops the hub of the request running in the current Fiber. */
    public function end(): void
    {
        $fiber = \Fiber::getCurrent();
        $request = $fiber === null ? $this->mainRequest : ($this->requests[$fiber] ?? null);
        if ($request === null || --$request->depth > 0) {
            return;
        }
        if ($fiber === null) {
            $this->mainRequest = null;
        } else {
            unset($this->requests[$fiber]);
            if (class_exists(\Pam\Async\FiberContext::class)) {
                \Pam\Async\FiberContext::remove(self::CONTEXT_KEY);
            }
        }
        if ($this->openRequests() === 0 && $this->baseline !== null) {
            // What code outside any request's Fiber wrote (a Fiber of its own,
            // an event loop callback) ends with the last request in flight.
            $this->worker = new Hub($this->worker->getClient(), clone $this->baseline);
        }
    }

    /** Requests whose hub is open (for tests and leak checks). */
    public function openRequests(): int
    {
        return count($this->requests) + ($this->mainRequest === null ? 0 : 1);
    }

    /** The hub of the current request, or the worker's hub outside requests. */
    public function current(): HubInterface
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            return $this->mainRequest->hub ?? $this->worker;
        }
        $request = $this->requests[$fiber] ?? null;
        if ($request !== null) {
            return $request->hub;
        }
        if (class_exists(\Pam\Async\FiberContext::class)) {
            $inherited = \Pam\Async\FiberContext::get(self::CONTEXT_KEY);
            if ($inherited instanceof HubInterface) {
                return $inherited;
            }
        }
        return $this->mainRequest->hub ?? $this->worker;
    }

    public function getClient(): ?ClientInterface
    {
        return $this->current()->getClient();
    }

    public function getLastEventId(): ?EventId
    {
        return $this->current()->getLastEventId();
    }

    public function pushScope(): Scope
    {
        return $this->current()->pushScope();
    }

    public function popScope(): bool
    {
        return $this->current()->popScope();
    }

    public function withScope(callable $callback)
    {
        return $this->current()->withScope($callback);
    }

    public function configureScope(callable $callback): void
    {
        $this->current()->configureScope($callback);
    }

    public function bindClient(ClientInterface $client): void
    {
        $this->current()->bindClient($client);
    }

    public function captureMessage(string $message, ?Severity $level = null, ?EventHint $hint = null): ?EventId
    {
        return $this->current()->captureMessage($message, $level, $hint);
    }

    public function captureException(\Throwable $exception, ?EventHint $hint = null): ?EventId
    {
        return $this->current()->captureException($exception, $hint);
    }

    public function captureEvent(Event $event, ?EventHint $hint = null): ?EventId
    {
        return $this->current()->captureEvent($event, $hint);
    }

    public function captureLastError(?EventHint $hint = null): ?EventId
    {
        return $this->current()->captureLastError($hint);
    }

    public function addBreadcrumb(Breadcrumb $breadcrumb): bool
    {
        return $this->current()->addBreadcrumb($breadcrumb);
    }

    public function captureCheckIn(
        string $slug,
        CheckInStatus $status,
        $duration = null,
        ?MonitorConfig $monitorConfig = null,
        ?string $checkInId = null,
    ): ?string {
        return $this->current()->captureCheckIn($slug, $status, $duration, $monitorConfig, $checkInId);
    }

    public function getIntegration(string $className): ?IntegrationInterface
    {
        return $this->current()->getIntegration($className);
    }

    /** @param array<string, mixed> $customSamplingContext */
    public function startTransaction(TransactionContext $context, array $customSamplingContext = []): Transaction
    {
        return $this->current()->startTransaction($context, $customSamplingContext);
    }

    public function getTransaction(): ?Transaction
    {
        return $this->current()->getTransaction();
    }

    public function getSpan(): ?Span
    {
        return $this->current()->getSpan();
    }

    public function setSpan(?Span $span): HubInterface
    {
        $this->current()->setSpan($span);
        return $this;
    }

    /** A copy of the scope of [hub], so the copy and the hub never share changes. */
    public static function copyScope(HubInterface $hub): Scope
    {
        $copy = new Scope();
        $hub->configureScope(static function (Scope $scope) use (&$copy): void {
            $copy = clone $scope;
        });
        return $copy;
    }
}
