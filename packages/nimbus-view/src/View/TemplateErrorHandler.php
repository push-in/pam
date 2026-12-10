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
 * The handler is installed around each render and the previous one is restored afterwards.
 * Error handlers are global to the process while PAM runs requests in Fibers, so a template
 * that suspends (a database call) lets other requests run under it: the handler only converts
 * errors raised in a Fiber that is rendering, and passes every other error, the deprecations and
 * the `@`-silenced ones to the previous handler.
 */
final class TemplateErrorHandler
{
    private const int CONVERTED = E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE;

    /** The levels `@` cannot silence: inside `@`, error_reporting() keeps only these. */
    private const int UNSILENCEABLE = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /** @var \WeakMap<object, int>|null renders in progress per Fiber */
    private static ?\WeakMap $fibers = null;

    /** Renders in progress outside any Fiber. */
    private static int $main = 0;

    /**
     * @template T
     * @param \Closure(): T $render
     * @return T
     */
    public static function during(\Closure $render): mixed
    {
        self::enter();
        $previous = null;
        $previous = set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0) use (&$previous): bool {
            if (($severity & self::CONVERTED) !== 0 && !self::silenced() && self::rendering()) {
                throw new \ErrorException($message, 0, $severity, $file, $line);
            }
            return is_callable($previous) ? (bool) $previous($severity, $message, $file, $line) : false;
        });
        try {
            return $render();
        } finally {
            restore_error_handler();
            self::leave();
        }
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
