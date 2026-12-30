<?php

declare(strict_types=1);

/*
 * The configuration gate: compares what /_runtime reported in a live worker of
 * each server and refuses the run when OPcache, the JIT or timestamp checks
 * differ, so no number compares a JIT against no JIT. A different PHP version
 * does not refuse: it is printed, and the report shows it.
 *
 *   php gate.php <server>=<runtime.json> ...
 *
 * Exit 0 when the settings match, 1 when they differ (one line per difference
 * on stderr), 2 when a file is missing or is not a /_runtime answer.
 */

const COMPARED = [
    'opcache.enable' => 'bool',
    'opcache_enabled' => 'bool',
    'opcache.jit' => 'string',
    'jit_on' => 'bool',
    'opcache.jit_buffer_size' => 'size',
    'opcache.validate_timestamps' => 'bool',
];

function normalize(mixed $value, string $kind): string
{
    return match ($kind) {
        'bool' => filter_var($value, FILTER_VALIDATE_BOOL) ? 'on' : 'off',
        'size' => (string) ini_parse_quantity((string) $value),
        default => strtolower(trim((string) $value)),
    };
}

$runtimes = [];
foreach (array_slice($argv, 1) as $argument) {
    [$server, $file] = array_pad(explode('=', $argument, 2), 2, '');
    $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if ($server === '' || !is_array($data) || !isset($data['php'], $data['sapi'])) {
        fwrite(STDERR, "gate: {$argument}: not a /_runtime answer\n");
        exit(2);
    }
    $runtimes[$server] = $data;
}
if (count($runtimes) < 2) {
    exit(0);
}

$reference = array_key_first($runtimes);
$differences = [];
foreach ($runtimes as $server => $data) {
    if ($server === $reference) {
        continue;
    }
    foreach (COMPARED as $key => $kind) {
        $expected = normalize($runtimes[$reference][$key] ?? null, $kind);
        $actual = normalize($data[$key] ?? null, $kind);
        if ($expected !== $actual) {
            $differences[] = "gate: {$server} has {$key}={$actual}, {$reference} has {$key}={$expected}";
        }
    }
    if ($data['php'] !== $runtimes[$reference]['php']) {
        fwrite(STDERR, "gate: note: {$server} runs PHP {$data['php']}, {$reference} runs PHP {$runtimes[$reference]['php']}\n");
    }
}
if ($differences !== []) {
    fwrite(STDERR, implode("\n", $differences) . "\ngate: refused, the servers do not run with the same OPcache and JIT settings\n");
    exit(1);
}
exit(0);
