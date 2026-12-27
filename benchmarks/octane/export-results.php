<?php

declare(strict_types=1);

// Turns one run of benchmarks/octane/run.sh into the two files a published
// number cites: <stamp>.csv (every measured round) and <stamp>.env (where and
// how it ran, with each runtime's settings as its worker reported them).
// Rounds of the one-CPU pass (results/one-cpu/) are rows with that
// server_cpuset; server_cores and cpu_us_per_request are empty for rounds
// that did not record them.
//
//   PAM_BENCH_RUN_URL=<run url> php benchmarks/octane/export-results.php <results dir> [<output dir>]
//
// The output directory defaults to benchmarks/octane/results/published. For a
// run of the Performance evidence workflow, download its artifact and pass
// the run's URL.

$directory = rtrim($argv[1] ?? __DIR__.'/results', '/');
$output = rtrim($argv[2] ?? __DIR__.'/results/published', '/');

$readJson = static function (string $path): array {
    if (!is_file($path)) {
        throw new RuntimeException("missing {$path}");
    }
    $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException("{$path} is not a JSON object");
    }

    return $data;
};

$metadata = $readJson("{$directory}/metadata.json");
$report = $readJson("{$directory}/report.json");

$runtimes = ['pam', 'frankenphp', 'frankenphp-match', 'openswoole'];
$routes = [
    'uncached' => '/api/ping',
    'blade' => '/api/blade',
    'database' => '/api/database',
    'large-json' => '/api/large-json',
    'edge-cache' => '/api/cached',
    'edge-comparison' => '/api/cached',
];

$parameters = $metadata['parameters'];
$passes = [[$directory, (string) ($parameters['server_cpuset'] ?? '')]];
if (is_dir("{$directory}/one-cpu")) {
    $passes[] = ["{$directory}/one-cpu", (string) ($parameters['one_cpu_cpuset'] ?? '')];
}
$files = [];
foreach ($passes as $pass => [$passDirectory, $cpuset]) {
    foreach (glob("{$passDirectory}/*.round-*.json") ?: [] as $file) {
        $files[] = [$pass, $cpuset, $file];
    }
}

$rows = [];
foreach ($files as [$pass, $cpuset, $file]) {
    $round = $readJson($file);
    $name = (string) $round['runtime'];
    $runtime = null;
    foreach ($runtimes as $candidate) {
        // frankenphp-match-* before frankenphp-*: the longest prefix wins.
        if (str_starts_with($name, "{$candidate}-") && ($runtime === null || strlen($candidate) > strlen($runtime))) {
            $runtime = $candidate;
        }
    }
    $scenario = $runtime === null ? null : substr($name, strlen($runtime) + 1);
    if ($runtime === null || !isset($routes[$scenario])) {
        throw new RuntimeException("unknown runtime and scenario in {$file}: {$name}");
    }
    $rows[] = [$pass, [
        (int) $round['round'],
        $runtime,
        $scenario,
        $routes[$scenario],
        sprintf('%.2f', (float) $round['rps']),
        sprintf('%.2f', $round['latency']['p50_us'] / 1000),
        sprintf('%.2f', $round['latency']['p99_us'] / 1000),
        (int) $round['errors'],
        $cpuset,
        isset($round['server_cores']) ? sprintf('%.3f', (float) $round['server_cores']) : '',
        isset($round['cpu_us_per_request']) ? sprintf('%.1f', (float) $round['cpu_us_per_request']) : '',
    ]];
}
if ($rows === []) {
    throw new RuntimeException("no rounds in {$directory}");
}
usort($rows, static fn (array $a, array $b): int => [$a[0], $a[1][0], array_search($a[1][1], $runtimes, true), $a[1][2]]
    <=> [$b[0], $b[1][0], array_search($b[1][1], $runtimes, true), $b[1][2]]);
$rows = array_column($rows, 1);

$stamp = gmdate('Ymd\THis\Z', strtotime((string) $metadata['generated_at']) ?: time());
if (!is_dir($output) && !mkdir($output, 0o777, true) && !is_dir($output)) {
    throw new RuntimeException("cannot create {$output}");
}

$csv = fopen("{$output}/{$stamp}.csv", 'wb');
if ($csv === false) {
    throw new RuntimeException("cannot write {$output}/{$stamp}.csv");
}
fputcsv($csv, [
    'round', 'runtime', 'scenario', 'route', 'rps', 'p50_ms', 'p99_ms', 'errors',
    'server_cpuset', 'server_cores', 'cpu_us_per_request',
], escape: '');
foreach ($rows as $row) {
    fputcsv($csv, $row, escape: '');
}
fclose($csv);

$tools = $metadata['tools'];
$host = $metadata['host'];
$gate = $report['measurement_gate'] ?? [];
// The run that produced the results: PAM_BENCH_RUN_URL when exporting a
// downloaded artifact, else the GitHub Actions run this executes in.
$runUrl = getenv('PAM_BENCH_RUN_URL') ?: '';
if ($runUrl === '' && (getenv('GITHUB_RUN_ID') ?: '') !== '') {
    $runUrl = sprintf(
        '%s/%s/actions/runs/%s',
        getenv('GITHUB_SERVER_URL') ?: 'https://github.com',
        getenv('GITHUB_REPOSITORY') ?: 'push-in/pam',
        getenv('GITHUB_RUN_ID'),
    );
}
$runUrl = $runUrl === '' ? 'local' : $runUrl;
$lines = [
    'date' => $metadata['generated_at'],
    'run' => $runUrl,
    'commit' => $metadata['source']['commit'].(($metadata['source']['dirty'] ?? true) ? ' (dirty)' : ''),
    'cpu' => sprintf('%s, %d logical CPUs', $host['cpu'], $host['logical_cpus']),
    'kernel' => $host['kernel'],
    'load before' => $host['load_average'],
    'server cpus' => sprintf(
        '%s, wrk cpus: %s%s',
        $parameters['server_cpuset'],
        $parameters['load_cpuset'],
        count($passes) > 1 ? ", one-CPU pass on cpu {$passes[1][1]}" : '',
    ),
    'workers' => sprintf(
        '%d, wrk: -t%d -c%d -d%s, warmup %s, rounds %d, runtime order %s',
        $parameters['workers'],
        $parameters['threads'],
        $parameters['connections'],
        $parameters['duration'],
        $parameters['warmup_duration'],
        $parameters['rounds'],
        implode(' ', $parameters['runtime_order']),
    ),
    'wrk' => $tools['wrk'],
    'pam' => sprintf('%s, sha256 %s', $tools['pam_version'], $tools['pam_sha256']),
    'frankenphp image' => sprintf(
        '%s, Dockerfile sha256 %s',
        $tools['frankenphp_image'],
        $tools['frankenphp_dockerfile_sha256'] ?? ($tools['frankenphp_repo_digest'] ?? '?'),
    ),
    'frankenphp' => 'php artisan octane:frankenphp (laravel/octane '.($tools['laravel_octane_version'] ?? '?').' Caddyfile)',
    'frankenphp-match' => 'benchmarks/octane/Caddyfile, sha256 '.($tools['frankenphp_match_caddyfile_sha256'] ?? '?'),
    'openswoole image' => sprintf('%s, Dockerfile sha256 %s', $tools['openswoole_image'], $tools['openswoole_dockerfile_sha256']),
    'pam-octane' => $tools['pam_octane_commit'] ?? '?',
    'measurement gate' => json_encode([
        'passed' => $gate['passed'] ?? false,
        'same_php_version' => $gate['same_php_version'] ?? false,
        'same_settings' => $gate['same_settings'] ?? false,
        'clean_source' => $gate['clean_source'] ?? false,
        'unstable_or_incomplete_runtimes' => $gate['unstable_or_incomplete_runtimes'] ?? [],
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
];
foreach ($runtimes as $runtime) {
    $identity = $report['runtime_identities'][$runtime] ?? null;
    $lines["settings {$runtime}"] = $identity === null
        ? 'missing'
        : json_encode($identity, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}
$env = '';
foreach ($lines as $key => $value) {
    $env .= "{$key}: {$value}\n";
}
file_put_contents("{$output}/{$stamp}.env", $env);

fwrite(STDOUT, "{$output}/{$stamp}.csv\n{$output}/{$stamp}.env\n");
