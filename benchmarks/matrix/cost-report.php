<?php

declare(strict_types=1);

/*
 * The table of cost.sh runs: for every framework and route, the instructions
 * (Ir) and system calls a request costs each server, and PAM's over each other
 * server's (below 1: PAM spends less), then the CPU time of a request with no
 * tool around the server. A number is the mean of its repeats; when
 * the repeats are more than 1% apart, the spread follows it. Under each table:
 * the memory of each server after the routes, the PHP version of each server
 * (from the runs' .env) and the routes a server answered wrong, with the reason.
 *
 *   php cost-report.php <results/cost/<stamp>.<framework>.<server>.csv>...
 */

$files = array_slice($argv, 1);
if ($files === []) {
    fwrite(STDERR, "usage: php cost-report.php <results/cost/*.csv>...\n");
    exit(2);
}
$values = [];
$notes = [];
$php = [];
$routes = [];
foreach ($files as $file) {
    $handle = is_file($file) ? fopen($file, 'r') : false;
    if ($handle === false) {
        fwrite(STDERR, "cost-report.php: cannot read {$file}\n");
        exit(2);
    }
    $header = fgetcsv($handle, escape: '');
    while (($row = fgetcsv($handle, escape: '')) !== false) {
        $r = array_combine($header, $row);
        [$framework, $server, $route, $metric] = [$r['framework'], $r['server'], $r['route'], $r['metric']];
        if ($route !== '') {
            $routes[$framework][$route] = true;
        }
        if ($metric === 'na') {
            $notes[$framework][] = "{$server} {$route}: n/d ({$r['note']})";
            $values[$framework][$route][$server]['na'] = [0.0];
            continue;
        }
        if ($r['note'] !== '') {
            $notes[$framework][] = "{$server} {$route} {$metric} repeat {$r['repeat']}: {$r['note']}";
        }
        // a number the run could not compute is missing, not 0
        if ($r['value'] !== '') {
            $values[$framework][$route][$server][$metric][] = (float) $r['value'];
        }
    }
    fclose($handle);
    $envFile = preg_replace('/\.csv$/', '.env', $file);
    foreach (is_file($envFile) ? (array) file($envFile, FILE_IGNORE_NEW_LINES) : [] as $line) {
        if (preg_match('/^runtime (\S+) (\S+): (\{.*\})$/', $line, $m) === 1) {
            $php[$m[1]][$m[2]] = (string) (json_decode($m[3], true)['php'] ?? '?');
        }
    }
}

/** @param list<float> $v */
function mean(array $v): float
{
    return array_sum($v) / max(count($v), 1);
}

/** @param list<float> $v */
function spread(array $v): float
{
    $m = mean($v);
    return count($v) < 2 || $m == 0.0 ? 0.0 : (max($v) - min($v)) / $m;
}

function cell(?array $byMetric, string $metric, int $decimals): string
{
    if ($byMetric === null) {
        return '';
    }
    if (isset($byMetric['na'])) {
        return 'n/d';
    }
    $v = $byMetric[$metric] ?? [];
    if ($v === []) {
        return '';
    }
    $text = number_format(mean($v), $decimals, '.', $decimals === 0 ? ',' : '');
    $s = spread($v);
    return $s > 0.01 ? sprintf('%s ±%.1f%%', $text, 100 * $s / 2) : $text;
}

function ratio(?array $pam, ?array $other, string $metric): string
{
    $a = $pam[$metric] ?? [];
    $b = $other[$metric] ?? [];
    if ($a === [] || $b === [] || mean($b) == 0.0 || isset($pam['na']) || isset($other['na'])) {
        return '';
    }
    return sprintf('%.2f', mean($a) / mean($b));
}

ksort($values);
foreach ($values as $framework => $byRoute) {
    $servers = [];
    foreach ($byRoute as $byServer) {
        $servers += array_fill_keys(array_keys($byServer), true);
    }
    $servers = array_keys($servers);
    usort($servers, static fn (string $a, string $b): int => ($b === 'pam') <=> ($a === 'pam') ?: strcmp($a, $b));
    $others = array_values(array_filter($servers, static fn (string $s): bool => $s !== 'pam'));
    $hasPam = in_array('pam', $servers, true);

    echo "\n### {$framework}\n\n";
    if (isset($php[$framework])) {
        $versions = array_map(static fn (string $s): string => "{$s} PHP " . ($php[$framework][$s] ?? '?'), $servers);
        echo implode(', ', $versions), count(array_unique($php[$framework])) > 1 ? ' (different PHP versions)' : '', "\n\n";
    }
    $head = ['Route'];
    foreach ($servers as $server) {
        $head[] = "{$server} Ir/req";
    }
    foreach ($hasPam ? $others : [] as $other) {
        $head[] = "pam ÷ {$other} Ir";
    }
    foreach ($servers as $server) {
        $head[] = "{$server} syscalls/req";
    }
    foreach ($hasPam ? $others : [] as $other) {
        $head[] = "pam ÷ {$other} syscalls";
    }
    foreach ($servers as $server) {
        $head[] = "{$server} CPU µs/req";
    }
    echo '| ', implode(' | ', $head), " |\n|", str_repeat(' --- |', count($head)), "\n";
    foreach (array_keys($routes[$framework] ?? []) as $route) {
        $line = [$route];
        $cells = $byRoute[$route] ?? [];
        foreach ($servers as $server) {
            $line[] = cell($cells[$server] ?? null, 'ir_per_req', 0);
        }
        foreach ($hasPam ? $others : [] as $other) {
            $line[] = ratio($cells['pam'] ?? null, $cells[$other] ?? null, 'ir_per_req');
        }
        foreach ($servers as $server) {
            $line[] = cell($cells[$server] ?? null, 'syscalls_per_req', 2);
        }
        foreach ($hasPam ? $others : [] as $other) {
            $line[] = ratio($cells['pam'] ?? null, $cells[$other] ?? null, 'syscalls_per_req');
        }
        foreach ($servers as $server) {
            $line[] = cell($cells[$server] ?? null, 'cpu_us_per_req', 1);
        }
        echo '| ', implode(' | ', $line), " |\n";
    }

    // memory after the last route each server answered (the routes run in order on one worker)
    $memory = [];
    foreach ($servers as $server) {
        foreach (array_reverse(array_keys($routes[$framework] ?? [])) as $route) {
            $m = $byRoute[$route][$server] ?? [];
            if (isset($m['anon_mib'])) {
                $memory[] = sprintf('%s anon %.1f MiB (pss %.1f)', $server, mean($m['anon_mib']), mean($m['pss_mib'] ?? [0.0]));
                break;
            }
        }
    }
    if ($memory !== []) {
        echo "\nMemory of the worker after every route: ", implode(', ', $memory), ".\n";
    }
    $idle = [];
    foreach ($servers as $server) {
        if (isset($byRoute[''][$server]['idle_ir_per_s'])) {
            $idle[] = sprintf('%s %s Ir/s', $server, number_format(mean($byRoute[''][$server]['idle_ir_per_s']), 0, '.', ','));
        }
    }
    if ($idle !== []) {
        echo "Idle (taken out of Ir/req): ", implode(', ', $idle), ".\n";
    }
    foreach (array_unique($notes[$framework] ?? []) as $note) {
        echo "- {$note}\n";
    }
}
