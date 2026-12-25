<?php

declare(strict_types=1);

namespace Pam\Compatibility\Tests;

use Pam\Internal\Duration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Pam\Async\delay;

if (!class_exists(Duration::class)) {
    require_once __DIR__ . '/../../../runtime/async.php';
}

/**
 * Durations in seconds become whole microseconds or milliseconds without a float-to-int cast
 * outside the int range, which PHP 8.5 warns about (board #1184).
 */
final class DurationTest extends TestCase
{
    /** @return iterable<string, array{float, int, int}> seconds, micros, millis */
    public static function durations(): iterable
    {
        yield 'zero' => [0.0, 0, 0];
        yield 'negative' => [-1.5, 0, 0];
        yield 'negative infinity' => [-INF, 0, 0];
        yield 'not a number' => [NAN, 0, 0];
        yield 'infinity' => [INF, PHP_INT_MAX, PHP_INT_MAX];
        yield 'a billion years' => [1e15, PHP_INT_MAX, 1_000_000_000_000_000_000];
        yield 'largest float' => [PHP_FLOAT_MAX, PHP_INT_MAX, PHP_INT_MAX];
        yield 'a tenth of a microsecond rounds up' => [1e-7, 1, 1];
        yield 'fifty milliseconds' => [0.05, 50_000, 50];
        yield 'a quarter second' => [0.25, 250_000, 250];
        yield 'just over a millisecond' => [0.0010001, 1001, 2];
    }

    #[DataProvider('durations')]
    public function testConvertsWithoutWarnings(float $seconds, int $micros, int $millis): void
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            self::assertSame($micros, Duration::micros($seconds));
            self::assertSame($millis, Duration::millis($seconds));
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $warnings);
    }

    public function testDelayOutsideAFiberStillSleeps(): void
    {
        $started = hrtime(true);
        delay(0.02);
        self::assertGreaterThanOrEqual(20_000_000, hrtime(true) - $started);
    }
}
