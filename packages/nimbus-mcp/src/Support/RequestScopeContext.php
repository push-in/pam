<?php

declare(strict_types=1);

namespace Nimbus\Mcp\Support;

use Closure;
use Mcp\Server\Fiber\FiberContextInterface;
use Nimbus\Auth\AuthContext;
use Nimbus\Auth\Principal;
use Nimbus\Container\Container;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * Carries the Nimbus request scope into the fibers the SDK runs handlers in.
 *
 * Nimbus container scopes belong to one fiber, and the SDK calls every tool, resource and
 * prompt handler inside a fiber of its own, where the request, the response and the
 * authenticated principal would be missing. The handler fiber starts a scope with the
 * caller's entries and ends it when the handler returns. The handler runs through the
 * {@see PamFiberScheduler}, so it can wait on PAM's asynchronous I/O.
 *
 * @internal
 */
final readonly class RequestScopeContext implements FiberContextInterface
{
    private const array ENTRIES = [Request::class, Response::class, Principal::class, AuthContext::class];

    public function __construct(
        private Container $container,
        private PamFiberScheduler $scheduler = new PamFiberScheduler(),
    ) {
    }

    public function wrap(Closure $handler): Closure
    {
        $entries = [];
        foreach (self::ENTRIES as $id) {
            $value = $this->container->scopedValue($id);
            if ($value !== null) {
                $entries[$id] = $value;
            }
        }
        $container = $this->container;

        return $this->scheduler->wrap(static function () use ($handler, $entries, $container): mixed {
            if ($entries === [] || $container->diagnostics()['scopedEntries'] > 0) {
                return $handler();
            }
            $container->beginScope($entries);
            try {
                return $handler();
            } finally {
                $container->endScope();
            }
        });
    }
}
