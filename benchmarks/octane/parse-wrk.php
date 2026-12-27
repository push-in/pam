<?php

declare(strict_types=1);

// The last three arguments, when given, are the server's CPU time over the
// measured round (clock ticks of its process tree), the clock ticks per second
// and the round's wall time in nanoseconds (run.sh).
if ($argc !== 4 && $argc !== 7) {
    fwrite(STDERR, "Usage: parse-wrk.php <runtime> <round> <output> [<server-cpu-ticks> <ticks-per-second> <elapsed-ns>]\n");
    exit(64);
}

[$script, $runtime, $round, $path] = $argv;
$contents = file_get_contents($path);
if (!is_string($contents)) {
    throw new RuntimeException("Cannot read wrk output: {$path}");
}

$number = static function (string $pattern) use ($contents): float {
    if (preg_match($pattern, $contents, $matches) !== 1) {
        throw new RuntimeException("Missing benchmark field matching {$pattern}");
    }

    return (float) $matches[1];
};

$latencyMicros = static function (string $label) use ($contents): int {
    if (preg_match('/^\s*'.preg_quote($label, '/').'\s+([0-9.]+)(us|ms|s)$/mi', $contents, $matches) !== 1) {
        throw new RuntimeException("Missing {$label} latency");
    }

    $multiplier = match ($matches[2]) {
        'us' => 1,
        'ms' => 1_000,
        's' => 1_000_000,
    };

    return (int) round((float) $matches[1] * $multiplier);
};

$errors = 0;
if (preg_match('/Socket errors: connect (\d+), read (\d+), write (\d+), timeout (\d+)/', $contents, $matches) === 1) {
    $errors = array_sum(array_map('intval', array_slice($matches, 1)));
}
if (preg_match('/Non-2xx or 3xx responses: (\d+)/', $contents, $matches) === 1) {
    $errors += (int) $matches[1];
}

$result = [
    'schema_version' => 1,
    'runtime' => $runtime,
    'round' => (int) $round,
    'requests' => (int) $number('/^\s*(\d+) requests in /m'),
    'rps' => $number('/Requests\/sec:\s+([0-9.]+)/'),
    'latency' => [
        'p50_us' => $latencyMicros('50%'),
        'p75_us' => $latencyMicros('75%'),
        'p90_us' => $latencyMicros('90%'),
        'p99_us' => $latencyMicros('99%'),
    ],
    'errors' => $errors,
];

if ($argc === 7) {
    $ticks = filter_var($argv[4], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $ticksPerSecond = filter_var($argv[5], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $elapsedNs = filter_var($argv[6], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($ticks === false || $ticksPerSecond === false || $elapsedNs === false || $result['requests'] < 1) {
        throw new RuntimeException("Invalid server CPU sample for {$path}");
    }
    $cpuSeconds = $ticks / $ticksPerSecond;
    // Cores the server kept busy during the round, and its CPU time per request.
    $result['server_cpu_seconds'] = round($cpuSeconds, 3);
    $result['server_cores'] = round($cpuSeconds / ($elapsedNs / 1e9), 3);
    $result['cpu_us_per_request'] = round($cpuSeconds * 1e6 / $result['requests'], 1);
}

file_put_contents(
    preg_replace('/\.txt$/', '.json', $path) ?: $path.'.json',
    json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
);
