<?php

declare(strict_types=1);

namespace Nimbus\Tests\Support;

use Pam\Observability\Telemetry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/** The tests that assert "nothing was logged" are only as good as this capture. */
#[CoversNothing]
final class TelemetryLogTest extends TestCase
{
    public function testItReturnsTheRecordsOfTheRunAndRestoresTheErrorLog(): void
    {
        $before = ini_get('error_log');

        $records = TelemetryLog::during(static function (): void {
            Telemetry::log('ERROR', 'Order {id} failed', ['id' => 42, 'reason' => 'card declined']);
            Telemetry::log('warning', 'Retrying');
            error_log('a line that is not a record');
        });

        self::assertSame(
            [
                ['level' => 'error', 'message' => 'Order 42 failed', 'context' => ['id' => 42, 'reason' => 'card declined']],
                ['level' => 'warning', 'message' => 'Retrying', 'context' => []],
            ],
            $records,
        );
        self::assertSame($before, ini_get('error_log'));
    }

    public function testItRestoresTheErrorLogWhenTheRunThrows(): void
    {
        $before = ini_get('error_log');
        try {
            TelemetryLog::during(static function (): never {
                throw new \RuntimeException('boom');
            });
            self::fail('The exception of the run reaches the caller.');
        } catch (\RuntimeException $expected) {
            self::assertSame('boom', $expected->getMessage());
        }
        self::assertSame($before, ini_get('error_log'));
    }
}
