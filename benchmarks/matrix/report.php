<?php

declare(strict_types=1);

/*
 * The table of a matrix run: for every framework and route, the median of the
 * rounds (req/s and p99) on each server, and PAM's req/s over each other
 * server's. A round that started or ended with the machine's 1-minute load above
 * MAX_LOAD (12 by default) is left out and counted under the table. The PHP
 * version of each server comes from the run's .env.
 *
 * A second table gives the CPU time the server's processes spent per request
 * (median of the rounds), with no round left out: on a busy machine req/s
 * follows how much CPU the server got, while the CPU it needs per request
 * moves much less, so that table still compares the servers when the first
 * one is empty. Runs before the cpu_us column have no second table.
 *
 *   php report.php <results/<stamp>.csv>
 */

$file = $argv[1] ?? '';
$handle = is_file($file) ? fopen($file, 'r') : false;
if ($handle === false) {
    fwrite(STDERR, "usage: php report.php <results/<stamp>.csv>\n");
    exit(2);
}
$maxLoad = (float) (getenv('MAX_LOAD') ?: 12);
// the PHP each server ran, from the run's .env (the gate lets a different version through)
$php = [];
$envFile = preg_replace('/\.csv$/', '.env', $file);
foreach (is_file($envFile) ? (array) file($envFile, FILE_IGNORE_NEW_LINES) : [] as $line) {
    if (preg_match('/^runtime (\S+) (\S+): (\{.*\})$/', $line, $m) === 1) {
        $php[$m[1]][$m[2]] = (string) (json_decode($m[3], true)['php'] ?? '?');
    }
}
$header = fgetcsv($handle, escape: '');
$cells = [];
$cpuCells = [];
$skipped = 0;
$errors = [];
while (($row = fgetcsv($handle, escape: '')) !== false) {
    $r = array_combine($header, $row);
    if (isset($r['cpu_us']) && (float) $r['cpu_us'] > 0) {
        $cpuCells[$r['framework']][$r['route']][$r['server']][] = (float) $r['cpu_us'];
    }
    if ((float) $r['load_start'] > $maxLoad || (float) $r['load_end'] > $maxLoad) {
        $skipped++;
        continue;
    }
    $cells[$r['framework']][$r['route']][$r['server']][] = $r;
    if ((int) $r['errors'] + (int) $r['non2xx'] > 0) {
        $errors[] = "{$r['framework']} {$r['server']} {$r['route']} round {$r['round']}: {$r['errors']} socket errors, {$r['non2xx']} non-2xx";
    }
}

function median(array $values): float
{
    sort($values);
    $n = count($values);
    return $n === 0 ? 0.0 : ($n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2);
}

foreach (array_keys($cells + $cpuCells) as $framework) {
    $routes = $cells[$framework] ?? [];
    $servers = [];
    foreach ($routes ?: $cpuCells[$framework] as $byServer) {
        $servers += array_fill_keys(array_keys($byServer), true);
    }
    $servers = array_keys($servers);
    usort($servers, static fn (string $a, string $b): int => ($b === 'pam') <=> ($a === 'pam') ?: strcmp($a, $b));
    $others = array_values(array_filter($servers, static fn (string $s): bool => $s !== 'pam'));

    echo "\n### {$framework}\n\n";
    if (isset($php[$framework])) {
        $versions = array_map(static fn (string $s): string => "{$s} PHP " . ($php[$framework][$s] ?? '?'), $servers);
        echo implode(', ', $versions), count(array_unique($php[$framework])) > 1 ? ' (different PHP versions)' : '', "\n\n";
    }
    $head = ['Route'];
    foreach ($servers as $server) {
        $head[] = "{$server} req/s";
        $head[] = "{$server} p99 ms";
    }
    if (in_array('pam', $servers, true)) {
        foreach ($others as $other) {
            $head[] = "pam ÷ {$other}";
        }
    }
    if ($routes === []) {
        echo "Every round is above the load limit: no req/s table.\n";
    } else {
        echo '| ', implode(' | ', $head), " |\n|", str_repeat(' --- |', count($head)), "\n";
    }
    foreach ($routes as $route => $byServer) {
        $line = ["`{$route}`"];
        $rps = [];
        foreach ($servers as $server) {
            $rounds = $byServer[$server] ?? [];
            $rps[$server] = median(array_map(static fn (array $r): float => (float) $r['rps'], $rounds));
            $line[] = $rounds === [] ? '-' : number_format($rps[$server], 0, '.', ',');
            $line[] = $rounds === [] ? '-' : number_format(median(array_map(static fn (array $r): float => (float) $r['p99_ms'], $rounds)), 2);
        }
        if (in_array('pam', $servers, true)) {
            foreach ($others as $other) {
                $line[] = ($rps['pam'] ?? 0) > 0 && ($rps[$other] ?? 0) > 0 ? sprintf('%.2f×', $rps['pam'] / $rps[$other]) : '-';
            }
        }
        echo '| ', implode(' | ', $line), " |\n";
    }
    if (isset($cpuCells[$framework])) {
        cpuTable($cpuCells[$framework]);
    }
}

/**
 * Server CPU per request: µs on each server, and each other server's over
 * PAM's (above 1 means PAM needs less CPU for the same request).
 *
 * @param array<string, array<string, list<float>>> $routes
 */
function cpuTable(array $routes): void
{
    $servers = [];
    foreach ($routes as $byServer) {
        $servers += array_fill_keys(array_keys($byServer), true);
    }
    $servers = array_keys($servers);
    usort($servers, static fn (string $a, string $b): int => ($b === 'pam') <=> ($a === 'pam') ?: strcmp($a, $b));
    $others = array_values(array_filter($servers, static fn (string $s): bool => $s !== 'pam'));
    $hasPam = in_array('pam', $servers, true);
    $head = ['Route'];
    foreach ($servers as $server) {
        $head[] = "{$server} CPU µs/req";
    }
    foreach ($hasPam ? $others : [] as $other) {
        $head[] = "{$other} ÷ pam";
    }
    echo "\nServer CPU per request, every round:\n\n";
    echo '| ', implode(' | ', $head), " |\n|", str_repeat(' --- |', count($head)), "\n";
    foreach ($routes as $route => $byServer) {
        $line = ["`{$route}`"];
        $cpu = [];
        foreach ($servers as $server) {
            $cpu[$server] = median($byServer[$server] ?? []);
            $line[] = $cpu[$server] > 0 ? number_format($cpu[$server], 1) : '-';
        }
        foreach ($hasPam ? $others : [] as $other) {
            $line[] = $cpu['pam'] > 0 && $cpu[$other] > 0 ? sprintf('%.2f×', $cpu[$other] / $cpu['pam']) : '-';
        }
        echo '| ', implode(' | ', $line), " |\n";
    }
}
echo "\n", $skipped === 0 ? 'Every round is in the table.' : "{$skipped} measurements left out: the 1-minute load was above {$maxLoad}.", "\n";
foreach ($errors as $error) {
    echo "- {$error}\n";
}
