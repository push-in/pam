<?php

declare(strict_types=1);

/*
 * The configuration gate: compares what /_runtime reported in a live worker of
 * each server and refuses the run when OPcache, the JIT or timestamp checks
 * differ, so no number compares a JIT against no JIT. A different PHP version
 * does not refuse: it is printed, and the report shows it.
 *
 *   php gate.php --ini=<php.ini> <server>=<runtime.json> ...
 *
 * The reference is the live `pam` worker when pam is one of the servers, and
 * otherwise the values of --ini (the settings a `pam start` worker runs with).
 * The --ini values are checked as well, so a run of one server, or of servers
 * that all agree with each other but not with pam, is refused too.
 *
 * Exit 0 when the settings match, 1 when they differ (one line per difference
 * on stderr), 2 when a file is missing or is not a /_runtime answer, or when
 * there is nothing to compare with (no pam and no --ini).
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

/**
 * What a /_runtime answer of a worker started with this php.ini reports.
 *
 * @return array<string, mixed>
 */
function expectedFromIni(string $file): array
{
    $ini = is_file($file) ? parse_ini_file($file, false, INI_SCANNER_RAW) : false;
    if (!is_array($ini) || !isset($ini['opcache.enable'], $ini['opcache.jit'], $ini['opcache.jit_buffer_size'])) {
        fwrite(STDERR, "gate: --ini={$file}: no opcache.enable, opcache.jit and opcache.jit_buffer_size\n");
        exit(2);
    }
    $enabled = filter_var($ini['opcache.enable'], FILTER_VALIDATE_BOOL);
    $jit = strtolower(trim((string) $ini['opcache.jit']));

    return $ini + [
        'opcache.validate_timestamps' => '1',
        'opcache_enabled' => $enabled,
        'jit_on' => $enabled && !in_array($jit, ['', '0', 'off', 'disable'], true)
            && ini_parse_quantity((string) $ini['opcache.jit_buffer_size']) > 0,
    ];
}

$runtimes = [];
$expected = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--ini=')) {
        $expected = expectedFromIni(substr($argument, 6));
        continue;
    }
    [$server, $file] = array_pad(explode('=', $argument, 2), 2, '');
    $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if ($server === '' || !is_array($data) || !isset($data['php'], $data['sapi'])) {
        fwrite(STDERR, "gate: {$argument}: not a /_runtime answer\n");
        exit(2);
    }
    $runtimes[$server] = $data;
}
if ($runtimes === []) {
    fwrite(STDERR, "gate: no /_runtime answer to check\n");
    exit(2);
}

if (isset($runtimes['pam'])) {
    $reference = 'pam';
    $checked = $expected === null ? $runtimes : $runtimes + ['conf/php.ini' => $expected];
} elseif ($expected !== null) {
    $reference = 'conf/php.ini';
    $checked = [$reference => $expected] + $runtimes;
} elseif (count($runtimes) >= 2) {
    $reference = array_key_first($runtimes);
    $checked = $runtimes;
} else {
    fwrite(STDERR, "gate: one server and no pam: pass --ini=<php.ini> to compare it with pam's settings\n");
    exit(2);
}

$differences = [];
foreach ($checked as $server => $data) {
    if ($server === $reference) {
        continue;
    }
    foreach (COMPARED as $key => $kind) {
        $want = normalize($checked[$reference][$key] ?? null, $kind);
        $actual = normalize($data[$key] ?? null, $kind);
        if ($want !== $actual) {
            $differences[] = "gate: {$server} has {$key}={$actual}, {$reference} has {$key}={$want}";
        }
    }
    if (isset($data['php'], $checked[$reference]['php']) && $data['php'] !== $checked[$reference]['php']) {
        fwrite(STDERR, "gate: note: {$server} runs PHP {$data['php']}, {$reference} runs PHP {$checked[$reference]['php']}\n");
    }
}
if ($differences !== []) {
    fwrite(STDERR, implode("\n", $differences) . "\ngate: refused, the servers do not run with the same OPcache and JIT settings\n");
    exit(1);
}
exit(0);
