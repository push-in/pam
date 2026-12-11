<?php

declare(strict_types=1);

namespace Nimbus\Tests\View;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * For tests that boot an application with ViewServiceProvider on PHPUnit's own TestCase: booting
 * installs nimbus-view's error handler, which this pops after the test, as Nimbus\Testing\TestCase
 * does, so that PHPUnit does not report the test as risky.
 */
trait RestoresErrorHandlers
{
    private mixed $errorHandlerBeforeTest = null;

    #[Before]
    protected function rememberErrorHandler(): void
    {
        $this->errorHandlerBeforeTest = self::topErrorHandler();
    }

    #[After]
    protected function restoreErrorHandlers(): void
    {
        while (($top = self::topErrorHandler()) !== null && $top !== $this->errorHandlerBeforeTest) {
            restore_error_handler();
        }
    }

    private static function topErrorHandler(): mixed
    {
        $top = set_error_handler(null);
        restore_error_handler();
        return $top;
    }
}
