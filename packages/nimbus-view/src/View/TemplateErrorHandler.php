<?php

declare(strict_types=1);

namespace Nimbus\View;

/**
 * @internal Turns the warnings and notices raised while a template renders (an undefined
 *           variable, a property read on null, a missing array key) into `\ErrorException`,
 *           which `Renderer` reports as a `ViewException` with the template's file and line.
 *           Without it PHP prints the warning against "eval()'d code" and the page renders
 *           with a blank where the value was.
 *
 * One handler is installed when the application boots (`ViewServiceProvider::boot()`), as
 * Laravel's `HandleExceptions` does, and stays installed: a render only marks that it started
 * and ended. Error handlers and their stack are global to the process while PAM runs requests in
 * Fibers, and a template that waits on I/O lets other requests run in between, so pushing and
 * popping a handler per render would pop another request's handler, or leave its own on top,
 * whenever those requests use set_error_handler()/restore_error_handler() around their own I/O.
 *
 * The handler only converts errors raised in a Fiber that is rendering, and passes every other
 * error, the deprecations and the `@`-silenced ones to the handler that was on top when it was
 * installed. A handler installed after it (an error tracker) sees the errors first: when it
 * reports an error as handled without calling the previous handler, nothing is converted.
 *
 * Without the provider (a ViewFactory used on its own, a CLI script), a render outside any Fiber
 * pushes the handler for its own duration and pops it when it is still on top; a render in a
 * Fiber without the provider converts nothing.
 */
final class TemplateErrorHandler
{
    private const int CONVERTED = E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE;

    /** The levels `@` cannot silence: inside `@`, error_reporting() keeps only these. */
    private const int UNSILENCEABLE = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /** @var \WeakMap<object, int>|null renders in progress per Fiber */
    private static ?\WeakMap $fibers = null;

    /** @var \WeakMap<object, true>|null the handlers this class created */
    private static ?\WeakMap $handlers = null;

    /** Renders in progress outside any Fiber. */
    private static int $main = 0;

    /**
     * Makes this class's handler the one on top of the error handler stack, unless it already is.
     * Called when the application boots; a second boot, or a test runner that restored the stack
     * it saw before the test (PHPUnit 11), gets the handler back on top.
     */
    public static function install(): void
    {
        if (!self::installed()) {
            self::push();
        }
    }

    /**
     * @template T
     * @param \Closure(): T $render
     * @return T
     */
    public static function during(\Closure $render): mixed
    {
        $pushed = \Fiber::getCurrent() === null && !self::installed() ? self::push() : null;
        self::enter();
        try {
            return $render();
        } finally {
            self::leave();
            if ($pushed !== null && self::current() === $pushed) {
                restore_error_handler();
            }
        }
    }

    /** Whether the handler on top of the stack is one of this class's. */
    private static function installed(): bool
    {
        $current = self::current();
        return $current instanceof \Closure && isset(self::handlers()[$current]);
    }

    private static function push(): \Closure
    {
        /** @var callable|null $previous set right below, once the handler is installed */
        $previous = null;
        $handler = static function (int $severity, string $message, string $file = '', int $line = 0) use (&$previous): bool {
            if (($severity & self::CONVERTED) !== 0 && !self::silenced() && self::rendering()) {
                throw new \ErrorException($message, 0, $severity, $file, $line);
            }
            return is_callable($previous) ? (bool) $previous($severity, $message, $file, $line) : false;
        };
        self::handlers()[$handler] = true;
        $previous = set_error_handler($handler);
        return $handler;
    }

    /** The handler on top of the stack, read without changing it. */
    private static function current(): mixed
    {
        $current = set_error_handler(null);
        restore_error_handler();
        return $current;
    }

    /** @return \WeakMap<object, true> */
    private static function handlers(): \WeakMap
    {
        if (self::$handlers === null) {
            /** @var \WeakMap<object, true> $handlers */
            $handlers = new \WeakMap();
            self::$handlers = $handlers;
        }
        return self::$handlers;
    }

    private static function enter(): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            self::$main++;
            return;
        }
        $fibers = self::fibers();
        $fibers[$fiber] = ($fibers[$fiber] ?? 0) + 1;
    }

    private static function leave(): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            self::$main--;
            return;
        }
        $fibers = self::fibers();
        $depth = ($fibers[$fiber] ?? 1) - 1;
        if ($depth > 0) {
            $fibers[$fiber] = $depth;
        } else {
            unset($fibers[$fiber]);
        }
    }

    /** @return \WeakMap<object, int> */
    private static function fibers(): \WeakMap
    {
        if (self::$fibers === null) {
            /** @var \WeakMap<object, int> $fibers */
            $fibers = new \WeakMap();
            self::$fibers = $fibers;
        }
        return self::$fibers;
    }

    /**
     * Whether the error comes from an `@` expression. Not `error_reporting() & $severity`: test
     * runners such as PHPUnit lower error_reporting() while their handler receives every error.
     */
    private static function silenced(): bool
    {
        return (error_reporting() & ~self::UNSILENCEABLE) === 0;
    }

    private static function rendering(): bool
    {
        $fiber = \Fiber::getCurrent();
        return $fiber === null ? self::$main > 0 : (self::fibers()[$fiber] ?? 0) > 0;
    }
}
