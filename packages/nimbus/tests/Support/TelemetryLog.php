<?php

declare(strict_types=1);

namespace Nimbus\Tests\Support;

/**
 * Reads what `Pam\Observability\Telemetry::log()` wrote. The PAM runtime and the
 * stand-in of tests/runtime.php both write one JSON record per line to the error
 * log, so the same assertion runs on the PHP of PAM and on a plain PHP.
 */
final class TelemetryLog
{
    /**
     * Runs $run with the error log in a temporary file and returns the records it got.
     *
     * @return list<array{level: string, message: string, context: array<array-key, mixed>}>
     */
    public static function during(callable $run): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'nimbus-telemetry-');
        $previous = ini_set('error_log', $file);
        try {
            $run();
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            @unlink($file);
        }

        $records = [];
        foreach ($lines === false ? [] : $lines as $line) {
            // error_log() to a file puts "[16-Dec-2026 18:40:00 UTC] " before each line.
            $record = json_decode((string) strstr($line, '{'), true);
            if (is_array($record) && is_string($record['level'] ?? null) && is_string($record['message'] ?? null)) {
                $context = $record['context'] ?? [];
                $records[] = ['level' => $record['level'], 'message' => $record['message'], 'context' => is_array($context) ? $context : []];
            }
        }

        return $records;
    }
}
