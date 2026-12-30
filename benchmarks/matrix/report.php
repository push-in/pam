<?php

declare(strict_types=1);

/*
 * The table of a matrix run: for every framework and route, the median of the
 * rounds (req/s and p99) on each server, and PAM's req/s over each other
 * server's. A round that started or ended with the machine's 1-minute load above
 * MAX_LOAD (12 by default) is left out and counted under the table.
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
    usort($servers, static fn (string $a, string $b): int => ($b === 'pam') <=> ($a === 'pam') ?: strcmp($a, $b));
    $others = array_values(array_filter($servers, static fn (string $s): bool => $s !== 'pam'));

    echo "\n### {$framework}\n\n";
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
    echo '| ', implode(' | ', $head), " |\n|", str_repeat(' --- |', count($head)), "\n";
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
}
echo "\n", $skipped === 0 ? 'Every round is in the table.' : "{$skipped} measurements left out: the 1-minute load was above {$maxLoad}.", "\n";
foreach ($errors as $error) {
    echo "- {$error}\n";
}
