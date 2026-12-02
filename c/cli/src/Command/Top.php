<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\ControlPlane;
use Pam\Cli\Ops\Errors;
use Pam\Cli\Ops\HttpEndpoint;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Term;

/** `pam top [ADMIN_URL] [--iterations N] [--interval-ms N] [--lag-warn-ms N] [--json]` (commands::top). */
final class Top implements Command
{
    private const VISIBLE_PREFIXES = [
        'pam_http_', 'pam_websocket_', 'pam_event_loop_', 'pam_process_', 'pam_php_', 'pam_cluster_', 'pam_pool_', 'pam_worker_',
    ];

    public static function names(): array
    {
        return ['top'];
    }

    public function run(array $args, Io $io): int
    {
        $address = 'http://127.0.0.1:3010';
        $addressSet = false;
        $iterations = 10;
        $intervalMs = 1000;
        $lagWarnMs = 10;
        $json = false;
        for ($index = 0; $index < count($args); $index++) {
            $option = $args[$index];
            if ($option === '--json') {
                $json = true;
                continue;
            }
            if (!str_starts_with($option, '-')) {
                if ($addressSet) {
                    throw Errors::command('top accepts only one admin URL');
                }
                $address = $option;
                $addressSet = true;
                continue;
            }
            if (!array_key_exists($index + 1, $args)) {
                throw Errors::command("{$option} requires a value");
            }
            $value = $args[++$index];
            switch ($option) {
                case '--iterations':
                    $iterations = self::unsigned($value) ?? throw Errors::command('--iterations requires a positive integer');
                    break;
                case '--interval-ms':
                    $intervalMs = self::unsigned($value) ?? throw Errors::command('--interval-ms requires a positive integer');
                    break;
                case '--lag-warn-ms':
                    $lagWarnMs = self::unsigned($value) ?? throw Errors::command('--lag-warn-ms requires a positive integer');
                    if ($lagWarnMs === 0 || $lagWarnMs > 60000) {
                        throw Errors::command('--lag-warn-ms must be between 1 and 60000');
                    }
                    break;
                default:
                    throw Errors::command("unknown top option: {$option}");
            }
        }
        try {
            return $this->top($io, $address, $iterations, $intervalMs, $lagWarnMs, $json);
        } catch (\RuntimeException $error) {
            throw Errors::command($error->getMessage());
        }
    }

    /** Rust `str::parse::<u64>()`: optional '+', digits, no overflow. */
    private static function unsigned(string $value): ?int
    {
        if (preg_match('/^\+?(\d+)$/', $value, $match) !== 1) {
            return null;
        }
        $digits = ltrim($match[1], '0');
        if (strlen($digits) > 19 || (strlen($digits) === 19 && strcmp($digits, (string) PHP_INT_MAX) > 0)) {
            return null;
        }
        return (int) $match[1];
    }

    private function top(Io $io, string $address, int $iterations, int $intervalMs, int $lagWarnMs, bool $json): int
    {
        if ($iterations === 0 || $intervalMs === 0 || $lagWarnMs === 0) {
            throw new \RuntimeException('top iterations, interval, and lag warning must be positive');
        }
        $endpoint = HttpEndpoint::parse(rtrim($address, '/') . '/' . ($json ? 'diagnostics' : 'metrics'))
            ->withOptionalBearerFromEnvironment();
        $ui = Term::stdout($io);
        for ($iteration = 0; $iteration < $iterations; $iteration++) {
            if ($iteration > 0) {
                usleep(min($intervalMs, 86400000) * 1000);
            }
            $body = $endpoint->responseBody();
            if ($json) {
                $diagnostics = ControlPlane::parseDiagnostics($body);
                $thresholdMicros = $lagWarnMs * 1000;
                $warned = count(array_filter($diagnostics['workers'], static fn (array $worker): bool => $worker['currentLagMicros'] >= $thresholdMicros));
                $ui->line(Json::encode([
                    'schemaVersion' => 1,
                    'sampleIndex' => $iteration + 1,
                    'sampleCount' => $iterations,
                    'sampledAtUnixMs' => (int) floor(microtime(true) * 1000),
                    'resultCode' => $warned === 0 ? 1 : 2,
                    'lagWarningMillis' => $lagWarnMs,
                    'warnedWorkerCount' => $warned,
                    'diagnostics' => $diagnostics,
                ]));
                continue;
            }
            $ui->clearScreen();
            $ui->line($ui->brand('PAM / LIVE TELEMETRY') . '  ' . $ui->muted(sprintf('sample %02d/%02d · %s', $iteration + 1, $iterations, $address)));
            $ui->line($ui->rule());
            $lagSeconds = $lagWarnMs / 1000;
            $lines = self::lines($body);
            $warned = 0;
            foreach ($lines as $line) {
                $lag = self::currentWorkerLagSeconds($line);
                if ($lag !== null && $lag >= $lagSeconds) {
                    $warned++;
                }
            }
            if ($warned === 0) {
                $ui->line($ui->status('ok', "no worker at or above {$lagWarnMs} ms current event-loop lag"));
            } else {
                $ui->line($ui->status('warn', "{$warned} worker(s) at or above {$lagWarnMs} ms current lag; inspect worker, generation, PID, and pool"));
            }
            foreach ($lines as $line) {
                if (!self::visible($line)) {
                    continue;
                }
                $space = strpos($line, ' ');
                if ($space === false) {
                    $ui->line('  ' . $ui->muted($line));
                    continue;
                }
                $metric = substr($line, 0, $space);
                $value = substr($line, $space + 1);
                $label = $metric . str_repeat(' ', max(0, 48 - mb_strlen($metric)));
                $lag = self::currentWorkerLagSeconds($line);
                if ($lag !== null && $lag >= $lagSeconds) {
                    $ui->line('  ' . $ui->warning($label) . " {$value} " . $ui->warning('[warn]'));
                } else {
                    $ui->line('  ' . $ui->accent($label) . " {$value}");
                }
            }
        }
        return 0;
    }

    /** Rust str::lines(): split on \n, strip one trailing \r, no final empty line. */
    private static function lines(string $body): array
    {
        if ($body === '') {
            return [];
        }
        $lines = explode("\n", $body);
        if (end($lines) === '') {
            array_pop($lines);
        }
        return array_map(static fn (string $line): string => str_ends_with($line, "\r") ? substr($line, 0, -1) : $line, $lines);
    }

    private static function visible(string $line): bool
    {
        foreach (self::VISIBLE_PREFIXES as $prefix) {
            if (str_starts_with($line, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function currentWorkerLagSeconds(string $line): ?float
    {
        $space = strpos($line, ' ');
        if ($space === false || !str_starts_with(substr($line, 0, $space), 'pam_worker_event_loop_lag_seconds{')) {
            return null;
        }
        $value = substr($line, $space + 1);
        if (preg_match('/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/', $value) !== 1) {
            return null;
        }
        $lag = (float) $value;
        return is_finite($lag) && $lag >= 0 ? $lag : null;
    }
}
