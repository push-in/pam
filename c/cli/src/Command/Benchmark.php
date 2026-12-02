<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Args;
use Pam\Cli\Ops\Errors;
use Pam\Cli\Ops\Term;

/**
 * `pam benchmark <http://url> [--requests N] [--concurrency N]`
 * (benchmark_options in src/main.rs, commands::benchmark).
 *
 * Rust runs one blocking client per thread; PHP has no threads, so up to
 * `concurrency` non-blocking connections run on one stream_select() loop.
 * Each request opens a connection (Connection: close), like the reference.
 * A response with status 200..499 is a success; latency covers connect to EOF.
 */
final class Benchmark implements Command
{
    private const MAX_RESPONSE_BYTES = 8388608;
    private const READ_TIMEOUT_SECONDS = 10.0;

    public static function names(): array
    {
        return ['benchmark'];
    }

    public function run(array $args, Io $io): int
    {
        if ($args === []) {
            throw Errors::command('benchmark requires an HTTP URL');
        }
        $url = array_shift($args);
        $requests = 100;
        $concurrency = 10;
        while ($args !== []) {
            $option = array_shift($args);
            if ($args === []) {
                throw Errors::command("{$option} requires a value");
            }
            $value = Args::unsigned(array_shift($args));
            if ($value === null || $value === 0) {
                throw Errors::command("{$option} requires a positive integer");
            }
            match ($option) {
                '--requests' => $requests = $value,
                '--concurrency' => $concurrency = $value,
                default => throw Errors::command("unknown benchmark option: {$option}"),
            };
        }
        [$host, $port, $target] = self::parseUrl($url);
        return $this->benchmark($io, $url, $host, $port, $target, $requests, $concurrency);
    }

    /** HttpEndpoint::parse(). @return array{string, int, string} */
    public static function parseUrl(string $url): array
    {
        if (!str_starts_with($url, 'http://')) {
            throw Errors::command('benchmark currently requires an http:// URL');
        }
        $rest = substr($url, 7);
        $slash = strpos($rest, '/');
        [$authority, $target] = $slash === false ? [$rest, ''] : [substr($rest, 0, $slash), substr($rest, $slash + 1)];
        $colon = strrpos($authority, ':');
        if ($colon !== false) {
            $port = Args::unsigned(substr($authority, $colon + 1));
            if ($port === null || $port > 65535) {
                throw Errors::command('invalid benchmark URL port');
            }
            $host = substr($authority, 0, $colon);
        } else {
            [$host, $port] = [$authority, 80];
        }
        if ($host === '') {
            throw Errors::command('benchmark URL host is empty');
        }
        return [$host, $port, "/{$target}"];
    }

    private function benchmark(Io $io, string $url, string $host, int $port, string $target, int $requests, int $concurrency): int
    {
        $request = "GET {$target} HTTP/1.1\r\nHost: {$host}\r\nConnection: close\r\n\r\n";
        $address = 'tcp://' . (str_contains($host, ':') && !str_starts_with($host, '[') ? "[{$host}]" : $host) . ":{$port}";
        $slots = min($concurrency, $requests);
        $started = hrtime(true);
        $issued = 0;
        $successful = 0;
        $latencies = [];
        /** @var array<int, array{stream: resource, began: int, pending: string, response: string, deadline: float}> $active */
        $active = [];

        while (count($latencies) < $requests) {
            while (count($active) < $slots && $issued < $requests) {
                $issued++;
                $began = hrtime(true);
                $stream = @stream_socket_client($address, $errno, $error, self::READ_TIMEOUT_SECONDS, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
                if ($stream === false) {
                    $latencies[] = (hrtime(true) - $began) / 1e6;
                    continue;
                }
                stream_set_blocking($stream, false);
                $active[(int) $stream] = ['stream' => $stream, 'began' => $began, 'pending' => $request, 'response' => '', 'deadline' => microtime(true) + self::READ_TIMEOUT_SECONDS];
            }
            if ($active === []) {
                continue;
            }
            $read = $write = [];
            $now = microtime(true);
            $nearest = PHP_FLOAT_MAX;
            foreach ($active as $id => $slot) {
                if ($slot['deadline'] <= $now) {
                    $this->finish($active, $id, $latencies, $successful, false);
                    continue;
                }
                $nearest = min($nearest, $slot['deadline']);
                if ($slot['pending'] !== '') {
                    $write[] = $slot['stream'];
                } else {
                    $read[] = $slot['stream'];
                }
            }
            if ($read === [] && $write === []) {
                continue;
            }
            $except = null;
            $wait = max(0.0, $nearest - microtime(true));
            $ready = @stream_select($read, $write, $except, (int) $wait, (int) (($wait - floor($wait)) * 1e6));
            if ($ready === false || $ready === 0) {
                continue;
            }
            foreach ($write as $stream) {
                $id = (int) $stream;
                $written = @fwrite($stream, $active[$id]['pending']);
                if ($written === false || ($written === 0 && feof($stream))) {
                    $this->finish($active, $id, $latencies, $successful, false);
                    continue;
                }
                $active[$id]['pending'] = (string) substr($active[$id]['pending'], $written);
            }
            foreach ($read as $stream) {
                $id = (int) $stream;
                $chunk = @fread($stream, 65536);
                if ($chunk === false) {
                    $this->finish($active, $id, $latencies, $successful, false);
                    continue;
                }
                if ($chunk !== '') {
                    $active[$id]['response'] .= $chunk;
                    if (strlen($active[$id]['response']) > self::MAX_RESPONSE_BYTES) {
                        $this->finish($active, $id, $latencies, $successful, false);
                    }
                    continue;
                }
                if (feof($stream)) {
                    $status = self::status($active[$id]['response']);
                    $this->finish($active, $id, $latencies, $successful, $status !== null && $status >= 200 && $status < 500);
                }
            }
        }
        $elapsed = (hrtime(true) - $started) / 1e9;
        sort($latencies, SORT_NUMERIC);
        $percentile = static function (float $fraction) use ($latencies): float {
            $index = (int) round(max(count($latencies) - 1, 0) * $fraction);
            return $latencies[$index] ?? 0.0;
        };
        $failed = $requests - $successful;
        $ui = Term::stdout($io);
        $label = static fn (string $text): string => $ui->muted(str_pad($text, 20));
        $ui->line($ui->brand('PAM / HTTP BENCHMARK') . '  ' . $ui->muted($url));
        $ui->line($ui->rule());
        $ui->line('  ' . $label('Requests') . ' ' . str_pad((string) $requests, 12, ' ', STR_PAD_LEFT));
        $ui->line('  ' . $label('Successful') . ' ' . str_pad($ui->success((string) $successful), 12, ' ', STR_PAD_LEFT));
        $ui->line('  ' . $label('Failed') . ' ' . str_pad($failed === 0 ? $ui->success((string) $failed) : $ui->danger((string) $failed), 12, ' ', STR_PAD_LEFT));
        $ui->line('  ' . $label('Throughput / sec') . ' ' . sprintf('%12.2f', $requests / max($elapsed, PHP_FLOAT_EPSILON)));
        $ui->line($ui->rule());
        foreach (['Latency p50' => 0.50, 'Latency p95' => 0.95, 'Latency p99' => 0.99] as $name => $fraction) {
            $ui->line('  ' . $label($name) . ' ' . sprintf('%9.3f', $percentile($fraction)) . ' ms');
        }
        return $successful !== $requests ? 1 : 0;
    }

    /** @param array<int, array> $active */
    private function finish(array &$active, int $id, array &$latencies, int &$successful, bool $ok): void
    {
        $latencies[] = (hrtime(true) - $active[$id]['began']) / 1e6;
        $successful += $ok ? 1 : 0;
        fclose($active[$id]['stream']);
        unset($active[$id]);
    }

    /** The status code of the first response line, or null. */
    private static function status(string $response): ?int
    {
        $line = strtok($response, "\n");
        if ($line === false) {
            return null;
        }
        $parts = preg_split('/\s+/', trim($line));
        $code = isset($parts[1]) ? Args::unsigned($parts[1]) : null;
        return $code !== null && $code <= 65535 ? $code : null;
    }
}
