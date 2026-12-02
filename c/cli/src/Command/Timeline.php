<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Args;
use Pam\Cli\Ops\Errors;
use Pam\Cli\Ops\Json;

/**
 * `pam timeline <snapshot.json|-> [--output trace.json]` (src/timeline.rs):
 * converts a DevTools diagnostic snapshot into a bounded Chrome trace,
 * keeping only codes and counters (no labels, URLs or request context).
 */
final class Timeline implements Command
{
    private const MAX_SNAPSHOT_BYTES = 1048576;
    private const MAX_SERVER_EVENTS = 1024;
    private const MAX_NATIVE_EVENTS = 8;
    private const MAX_NATIVE_REQUEST_BYTES = 1048576;
    private const MAX_NATIVE_RESPONSE_BYTES = 921600;

    public static function names(): array
    {
        return ['timeline'];
    }

    public function run(array $args, Io $io): int
    {
        $input = null;
        $output = null;
        for ($index = 0; $index < count($args); $index++) {
            $argument = $args[$index];
            if ($argument === '--output') {
                $output = $args[++$index] ?? throw Errors::command('--output requires a path');
            } elseif (str_starts_with($argument, '-') && $argument !== '-') {
                throw Errors::command("unknown timeline option: {$argument}");
            } elseif ($input === null) {
                $input = $argument;
            } else {
                throw Errors::command('timeline accepts one diagnostic snapshot');
            }
        }
        if ($input === null) {
            throw Errors::command('timeline requires a diagnostic snapshot path or - for standard input');
        }
        $trace = $this->export($this->readSnapshot($input));
        $this->writeOutput($io, $output, Json::pretty($trace));
        return 0;
    }

    private function readSnapshot(string $path): mixed
    {
        if ($path === '-') {
            $bytes = stream_get_contents(STDIN, self::MAX_SNAPSHOT_BYTES + 1);
            if ($bytes === false) {
                throw Errors::command('cannot read diagnostic snapshot: ' . (error_get_last()['message'] ?? 'read failed'));
            }
            if (strlen($bytes) > self::MAX_SNAPSHOT_BYTES) {
                throw Errors::command('diagnostic snapshot exceeds the 1 MiB limit');
            }
        } else {
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat === false) {
                throw Errors::command("cannot inspect {$path}: " . Args::osError($path));
            }
            if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > self::MAX_SNAPSHOT_BYTES) {
                throw Errors::command('diagnostic snapshot must be a regular file no larger than 1 MiB');
            }
            $bytes = @file_get_contents($path);
            if ($bytes === false) {
                throw Errors::command("cannot read {$path}: " . Args::osError($path));
            }
        }
        try {
            return Json::decode($bytes);
        } catch (\JsonException $error) {
            throw Errors::command("invalid diagnostic snapshot: {$error->getMessage()}");
        }
    }

    private function writeOutput(Io $io, ?string $path, string $json): void
    {
        if ($path === null) {
            $io->out($json . "\n");
            return;
        }
        $file = @fopen($path, 'x');
        if ($file === false) {
            throw Errors::command("cannot create timeline {$path}: " . (file_exists($path) ? 'File exists (os error 17)' : Args::osError(dirname($path))));
        }
        $written = fwrite($file, $json . "\n") === strlen($json) + 1 && fflush($file) && fsync($file);
        fclose($file);
        if (!$written) {
            throw Errors::command("cannot write timeline {$path}: write failed");
        }
        $io->out("Wrote bounded performance timeline to {$path}.\n");
    }

    private function export(mixed $snapshot): array
    {
        $schema = $this->unsigned($snapshot, 'schemaVersion');
        $surface = $this->unsigned($snapshot, 'surfaceCode');
        $captured = $this->unsigned($snapshot, 'capturedAtUnixMs');
        if ($schema !== 1 || $surface < 1 || $surface > 3) {
            throw Errors::command('timeline requires a DevTools snapshot with schemaVersion 1 and surfaceCode 1, 2, or 3');
        }
        $events = match ($surface) {
            1 => $this->serverEvents($snapshot),
            2 => $this->nativeEvents($snapshot),
            3 => $this->desktopEvents($snapshot),
        };
        return [
            'schemaVersion' => 1,
            'sourceSurfaceCode' => $surface,
            'capturedAtUnixMs' => $captured,
            'displayTimeUnit' => 'ms',
            'traceEvents' => $events,
        ];
    }

    private function serverEvents(array $snapshot): array
    {
        $events = $snapshot['events'] ?? null;
        if (!is_array($events) || !array_is_list($events)) {
            throw Errors::command('Server diagnostic snapshot requires an events array');
        }
        if (count($events) > self::MAX_SERVER_EVENTS) {
            throw Errors::command('Server diagnostic timeline exceeds 1024 events');
        }
        $first = null;
        foreach ($events as $event) {
            $timestamp = is_array($event) ? ($event['timestampNanoseconds'] ?? null) : null;
            if (is_int($timestamp) && $timestamp >= 0 && ($first === null || $timestamp < $first)) {
                $first = $timestamp;
            }
        }
        $first ??= 0;
        $trace = [];
        foreach ($events as $event) {
            $kind = $this->unsigned($event, 'kind');
            $timestamp = $this->unsigned($event, 'timestampNanoseconds');
            [$name, $category] = match ($kind) {
                1 => ['request.start', 'pam.server.request'],
                2 => ['request.end', 'pam.server.request'],
                3 => ['fiber.suspend', 'pam.server.fiber'],
                4 => ['fiber.resume', 'pam.server.fiber'],
                5 => ['io.start', 'pam.server.io'],
                6 => ['io.end', 'pam.server.io'],
                7 => ['request.cleanup', 'pam.server.request'],
                8 => ['runtime.error', 'pam.server.error'],
                default => throw Errors::command('Server diagnostic event kind must be between 1 and 8'),
            };
            $trace[] = ['name' => $name, 'cat' => $category, 'ph' => 'i', 'ts' => intdiv(max(0, $timestamp - $first), 1000), 'pid' => 1, 'tid' => 1, 's' => 't'];
        }
        return $trace;
    }

    private function nativeEvents(array $snapshot): array
    {
        $events = $snapshot['timeline'] ?? null;
        if (!is_array($events) || !array_is_list($events)) {
            throw Errors::command('Native diagnostic snapshot requires a timeline array');
        }
        if (count($events) > self::MAX_NATIVE_EVENTS) {
            throw Errors::command('Native diagnostic timeline exceeds 8 events');
        }
        $timestamp = 0;
        $trace = [];
        foreach ($events as $event) {
            $kind = $this->unsigned($event, 'kindCode');
            $duration = $this->unsigned($event, 'durationMicros');
            $failed = is_array($event) && is_bool($event['failed'] ?? null) ? $event['failed'] : false;
            $name = match ($kind) {
                1 => 'native.module_call',
                2 => 'native.event',
                3 => 'native.error',
                4 => 'native.lifecycle',
                5 => 'native.network',
                default => throw Errors::command('Native timeline kindCode must be between 1 and 5'),
            };
            $arguments = ['failed' => $failed];
            if ($kind === 5) {
                $method = $this->unsigned($event, 'methodCode');
                if ($method < 1 || $method > 5) {
                    throw Errors::command('Native network methodCode must be between 1 and 5');
                }
                $arguments['method_code'] = $method;
                $status = $this->optionalUnsigned($event, 'statusCode');
                if ($status !== null) {
                    if ($status < 100 || $status > 599) {
                        throw Errors::command('Native network statusCode must be between 100 and 599');
                    }
                    $arguments['status_code'] = $status;
                }
                foreach ([['requestBytes', 'request_bytes', self::MAX_NATIVE_REQUEST_BYTES], ['responseBytes', 'response_bytes', self::MAX_NATIVE_RESPONSE_BYTES]] as [$source, $target, $maximum]) {
                    $bytes = $this->optionalUnsigned($event, $source);
                    if ($bytes !== null) {
                        if ($bytes > $maximum) {
                            throw Errors::command("Native network {$source} exceeds its limit");
                        }
                        $arguments[$target] = $bytes;
                    }
                }
            }
            ksort($arguments, SORT_STRING);
            $trace[] = ['name' => $name, 'cat' => 'pam.native', 'ph' => 'X', 'ts' => $timestamp, 'pid' => 2, 'tid' => 1, 'dur' => $duration, 'args' => $arguments];
            $timestamp = min(PHP_INT_MAX, $timestamp + max($duration, 1));
        }
        return $trace;
    }

    private function desktopEvents(array $snapshot): array
    {
        $arguments = [];
        foreach ([
            'totalCommands' => 'total_commands',
            'failedCommands' => 'failed_commands',
            'activeCommands' => 'active_commands',
            'averageCommandMicroseconds' => 'average_command_microseconds',
            'primaryWorkerGeneration' => 'primary_worker_generation',
            'parallelWorkers' => 'parallel_workers',
            'eventCursor' => 'event_cursor',
        ] as $source => $target) {
            $arguments[$target] = $this->unsigned($snapshot, $source);
        }
        ksort($arguments, SORT_STRING);
        return [['name' => 'desktop.runtime', 'cat' => 'pam.desktop', 'ph' => 'C', 'ts' => 0, 'pid' => 3, 'tid' => 1, 'args' => $arguments]];
    }

    private function unsigned(mixed $value, string $field): int
    {
        $number = is_array($value) && !array_is_list($value) ? ($value[$field] ?? null) : null;
        if (!is_int($number) || $number < 0) {
            throw Errors::command("diagnostic snapshot requires unsigned integer {$field}");
        }
        return $number;
    }

    private function optionalUnsigned(mixed $value, string $field): ?int
    {
        if (!is_array($value) || !array_key_exists($field, $value) || $value[$field] === null) {
            return null;
        }
        return $this->unsigned($value, $field);
    }
}
