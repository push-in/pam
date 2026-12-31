<?php

declare(strict_types=1);

/*
 * The table of a matrix run: for every framework and route, the median of the
 * rounds (req/s and p99) on each server, and PAM's req/s over each other
 * server's. A round that started or ended with the machine's 1-minute load above
 * MAX_LOAD (12 by default) is left out and counted under the table. Under it,
 * the memory of each server's process tree over the same rounds: the median
 * PSS, and the median of the part the kernel cannot drop (anon: heaps and
 * OPcache), which is the one compared. The PHP version of each server comes
 * from the run's .env. Every server whose name starts with "pam" (pam, and
 * pam-cache in benchmarks/core) gets the ratio columns.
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
$skipped = 0;
$errors = [];
while (($row = fgetcsv($handle, escape: '')) !== false) {
    $r = array_combine($header, $row);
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

foreach ($cells as $framework => $routes) {
    $servers = [];
    foreach ($routes as $byServer) {
        $servers += array_fill_keys(array_keys($byServer), true);
    }
    $servers = array_keys($servers);
    $isPam = static fn (string $s): bool => $s === 'pam' || str_starts_with($s, 'pam-');
    usort($servers, static fn (string $a, string $b): int => $isPam($b) <=> $isPam($a) ?: strcmp($a, $b));
    $pams = array_values(array_filter($servers, $isPam));
    $others = array_values(array_filter($servers, static fn (string $s): bool => !$isPam($s)));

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
    foreach ($pams as $pam) {
        foreach ($others as $other) {
            $head[] = "{$pam} ÷ {$other}";
        }
    }
    echo '| ', implode(' | ', $head), " |\n|", str_repeat(' --- |', count($head)), "\n";
    foreach ($routes as $route => $byServer) {
        $line = ["`{$route}`"];
        $rps = [];
        foreach ($servers as $server) {
            $rounds = $byServer[$server] ?? [];
            $rps[$server] = median(array_map(static fn (array $r): float => (float) $r['rps'], $rounds));
            $line[] = $rounds === [] ? '-' : number_format($rps[$server], 0, '.', ',');
            // a round without a percentile (empty, or the 0 of an older CSV) is left out of the median
            $p99 = array_values(array_filter(
                array_map(static fn (array $r): float => (float) $r['p99_ms'], $rounds),
                static fn (float $ms): bool => $ms > 0,
            ));
            $line[] = $p99 === [] ? '-' : number_format(median($p99), 2);
        }
        foreach ($pams as $pam) {
            foreach ($others as $other) {
                $line[] = ($rps[$pam] ?? 0) > 0 && ($rps[$other] ?? 0) > 0 ? sprintf('%.2f×', $rps[$pam] / $rps[$other]) : '-';
            }
        }
        echo '| ', implode(' | ', $line), " |\n";
    }

    // memory: every round of every route of a server (anon_mib is missing in CSVs of older runs)
    $memory = [];
    foreach ($routes as $byServer) {
        foreach ($byServer as $server => $rounds) {
            foreach ($rounds as $r) {
                $memory[$server]['pss'][] = (float) $r['pss_mib'];
                if (isset($r['anon_mib'])) {
                    $memory[$server]['anon'][] = (float) $r['anon_mib'];
                }
            }
        }
    }
    $anon = [];
    echo "\n| Memory (MiB, median) |";
    foreach ($servers as $server) {
        echo " {$server} |";
    }
    echo "\n|", str_repeat(' --- |', count($servers) + 1), "\n| PSS |";
    foreach ($servers as $server) {
        echo ' ', isset($memory[$server]) ? number_format(median($memory[$server]['pss']), 1) : '-', ' |';
    }
    echo "\n| anon |";
    foreach ($servers as $server) {
        $anon[$server] = median($memory[$server]['anon'] ?? []);
        echo ' ', $anon[$server] > 0 ? number_format($anon[$server], 1) : '-', ' |';
    }
    echo "\n";
    $ratios = [];
    foreach ($pams as $pam) {
        foreach ($others as $other) {
            if ($anon[$pam] > 0 && $anon[$other] > 0) {
                $ratios[] = sprintf('%s ÷ %s %.2f×', $pam, $other, $anon[$pam] / $anon[$other]);
            }
        }
    }
    if ($ratios !== []) {
        echo "\nanon: ", implode(', ', $ratios), "\n";
    }
}
echo "\n", $skipped === 0 ? 'Every round is in the table.' : "{$skipped} measurements left out: the 1-minute load was above {$maxLoad}.", "\n";
foreach ($errors as $error) {
    echo "- {$error}\n";
}
