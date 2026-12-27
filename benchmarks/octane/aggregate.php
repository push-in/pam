<?php

declare(strict_types=1);

$directory = $argv[1] ?? __DIR__.'/results';

/** @return array<string, list<array<string, mixed>>> rounds by runtime-scenario name */
$readRounds = static function (string $directory): array {
    $runtimes = [];
    foreach (glob(rtrim($directory, '/').'/*.round-*.json') ?: [] as $file) {
        $result = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($result) || !is_string($result['runtime'] ?? null)) {
            continue;
        }
        $runtimes[$result['runtime']][] = $result;
    }
    ksort($runtimes, SORT_STRING);

    return $runtimes;
};

$median = static function (array $values): float {
    sort($values, SORT_NUMERIC);
    $count = count($values);
    if ($count === 0) {
        throw new RuntimeException('Cannot calculate a median without values.');
    }
    $middle = intdiv($count, 2);

    return $count % 2 === 1
        ? (float) $values[$middle]
        : ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
};

$summarize = static function (array $runtimes) use ($median): array {
    $summary = [];
    foreach ($runtimes as $runtime => $rounds) {
        $rpsValues = array_map('floatval', array_column($rounds, 'rps'));
        $rpsMedian = $median($rpsValues);
        $absoluteDeviations = array_map(
            static fn (float $value): float => abs($value - $rpsMedian),
            $rpsValues,
        );
        $summary[$runtime] = [
            'rounds' => count($rounds),
            'median_rps' => $rpsMedian,
            'rps_relative_mad' => $rpsMedian > 0 ? $median($absoluteDeviations) / $rpsMedian : 1.0,
            'median_p99_us' => $median(array_map(
                static fn (array $round): int => (int) $round['latency']['p99_us'],
                $rounds,
            )),
            'errors' => array_sum(array_column($rounds, 'errors')),
        ];
        // Cores the server kept busy and its CPU time per request,
        // when every round recorded them.
        $cores = array_column($rounds, 'server_cores');
        $cpuPerRequest = array_column($rounds, 'cpu_us_per_request');
        if (count($cores) === count($rounds) && count($cpuPerRequest) === count($rounds)) {
            $summary[$runtime]['median_server_cores'] = $median($cores);
            $summary[$runtime]['median_cpu_us_per_request'] = $median($cpuPerRequest);
        }
    }

    return $summary;
};

// frankenphp is FrankenPHP as `php artisan octane:frankenphp` runs it;
// frankenphp_match is FrankenPHP with every request sent to the worker.
$competitors = ['frankenphp' => 'frankenphp', 'frankenphp_match' => 'frankenphp-match', 'openswoole' => 'openswoole'];
$dynamicScenarios = ['uncached', 'blade', 'database', 'large-json'];
$compare = static function (array $summary) use ($competitors, $dynamicScenarios): array {
    $comparison = [];
    $pairs = [];
    foreach ($dynamicScenarios as $scenario) {
        foreach ($competitors as $key => $competitor) {
            $pairs[str_replace('-', '_', $scenario)."_{$key}"] = ["pam-{$scenario}", "{$competitor}-{$scenario}"];
        }
    }
    foreach ($competitors as $key => $competitor) {
        $pairs["edge_cache_{$key}"] = ['pam-edge-cache', "{$competitor}-edge-comparison"];
    }
    // PAM over the competitor: above 1 for throughput is better, below 1 for
    // p99 and CPU per request.
    $fields = ['rps' => 'median_rps', 'p99' => 'median_p99_us', 'cpu_per_request' => 'median_cpu_us_per_request'];
    foreach ($pairs as $name => [$pamRuntime, $competitorRuntime]) {
        foreach ($fields as $suffix => $field) {
            $pamValue = $summary[$pamRuntime][$field] ?? null;
            $competitorValue = $summary[$competitorRuntime][$field] ?? null;
            if (is_float($pamValue) && is_float($competitorValue) && $competitorValue > 0) {
                $comparison["{$name}_{$suffix}_ratio"] = round($pamValue / $competitorValue, 3);
            }
        }
    }

    return $comparison;
};

$summary = $summarize($readRounds($directory));
$comparison = $compare($summary);

// The floor holds against both FrankenPHP configurations.
$dynamicFrankenRatios = array_filter(
    $comparison,
    static fn (string $name): bool => (str_ends_with($name, '_frankenphp_rps_ratio')
            || str_ends_with($name, '_frankenphp_match_rps_ratio'))
        && !str_starts_with($name, 'edge_cache_'),
    ARRAY_FILTER_USE_KEY,
);
$minimumDynamicRatio = (float) (getenv('PAM_BENCH_MIN_DYNAMIC_RATIO') ?: 0.80);
$failedDynamicScenarios = array_keys(array_filter(
    $dynamicFrankenRatios,
    static fn (float $ratio): bool => $ratio < $minimumDynamicRatio,
));
$maximumDynamicP99Micros = max(
    1,
    (int) (getenv('PAM_BENCH_MAX_DYNAMIC_P99_US') ?: 100_000),
);
$dynamicPamSummaries = array_filter(
    $summary,
    static fn (string $name): bool => str_starts_with($name, 'pam-')
        && $name !== 'pam-edge-cache',
    ARRAY_FILTER_USE_KEY,
);
$failedP99Scenarios = array_keys(array_filter(
    $dynamicPamSummaries,
    static fn (array $runtime): bool => $runtime['median_p99_us'] > $maximumDynamicP99Micros,
));
$requiredRounds = max(5, (int) (getenv('PAM_BENCH_MIN_ROUNDS') ?: 5));
$isUnstable = static fn (array $runtime): bool => $runtime['rounds'] < $requiredRounds
    || $runtime['rps_relative_mad'] > 0.05;
$unstableRuntimes = array_keys(array_filter($summary, $isUnstable));
$metadataPath = rtrim($directory, '/').'/metadata.json';
$metadata = is_file($metadataPath)
    ? json_decode((string) file_get_contents($metadataPath), true, flags: JSON_THROW_ON_ERROR)
    : [];

// The one-CPU pass (run.sh): the dynamic scenarios again, with every
// server on one CPU. Its runtimes count for the measurement gate as
// one-cpu/<name>, and a pass the metadata announces must have every runtime
// and scenario.
$oneCpu = null;
$oneCpuCpuset = $metadata['parameters']['one_cpu_cpuset'] ?? null;
$oneCpuDirectory = rtrim($directory, '/').'/one-cpu';
if ((is_string($oneCpuCpuset) && $oneCpuCpuset !== '') || is_dir($oneCpuDirectory)) {
    $oneCpuSummary = $summarize($readRounds($oneCpuDirectory));
    $oneCpu = [
        'server_cpuset' => $oneCpuCpuset,
        'summary' => $oneCpuSummary,
        'comparison' => $compare($oneCpuSummary),
    ];
    foreach (['pam', ...array_values($competitors)] as $runtime) {
        foreach ($dynamicScenarios as $scenario) {
            if (!isset($oneCpuSummary["{$runtime}-{$scenario}"])) {
                $unstableRuntimes[] = "one-cpu/{$runtime}-{$scenario}";
            }
        }
    }
    foreach (array_keys(array_filter($oneCpuSummary, $isUnstable)) as $runtime) {
        $unstableRuntimes[] = "one-cpu/{$runtime}";
    }
}
$runtimeIdentities = [];
$expectedRuntimes = ['pam', 'frankenphp', 'frankenphp-match', 'openswoole'];
foreach ($expectedRuntimes as $runtime) {
    $path = rtrim($directory, '/')."/runtime.{$runtime}.json";
    if (is_file($path) && filesize($path) > 0) {
        $runtimeIdentities[$runtime] = json_decode(
            (string) file_get_contents($path),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
// A runtime that did not report its PHP version fails the gate (array_column()
// would skip it and compare the others only).
$phpVersions = array_map(
    static fn (array $identity): mixed => $identity['php_version'] ?? null,
    $runtimeIdentities,
);
$samePhpVersion = count($runtimeIdentities) === count($expectedRuntimes)
    && !in_array(null, $phpVersions, true)
    && count(array_unique($phpVersions)) === 1
    ? reset($phpVersions)
    : false;
// The settings a fair comparison keeps equal, as each worker reported them
// (pam-octane's /api/runtime fixture route).
$comparedSettings = [
    'opcache.enable',
    'opcache.validate_timestamps',
    'opcache.jit',
    'opcache.jit_buffer_size',
];
$settings = [];
foreach ($comparedSettings as $name) {
    $settings[$name] = [];
    foreach ($runtimeIdentities as $runtime => $identity) {
        $settings[$name][$runtime] = $identity['ini'][$name] ?? null;
    }
}
$sameSettings = count($runtimeIdentities) === count($expectedRuntimes)
    && array_all($settings, static fn (array $values): bool =>
        !in_array(null, $values, true) && count(array_unique($values)) === 1);
$runtimePreflightPassed = count($runtimeIdentities) === count($expectedRuntimes)
    && $samePhpVersion !== false
    && $sameSettings
    && array_all($runtimeIdentities, static fn (array $identity): bool =>
        ($identity['opcache'] ?? false) === true
        && ($identity['jit_enabled'] ?? false) === true
        && ($identity['debug'] ?? true) === false
    );
$cleanSource = ($metadata['source']['dirty'] ?? true) === false;

$report = [
    'schema_version' => 1,
    'generated_at' => gmdate(DATE_ATOM),
    'summary' => $summary,
    'comparison' => $comparison,
    'one_cpu' => $oneCpu,
    'five_x_gate' => [
        'target' => 5.0,
        'scenario' => 'opt-in PAM edge cache versus full Laravel execution',
        'passed_frankenphp' => ($comparison['edge_cache_frankenphp_rps_ratio'] ?? 0) >= 5.0,
    ],
    'dynamic_gate' => [
        'minimum_throughput_ratio' => $minimumDynamicRatio,
        'scenario' => 'JSON, Blade, SQLite and large JSON with equal workers and equivalent OPcache/JIT settings',
        'passed_frankenphp' => $dynamicFrankenRatios !== [] && $failedDynamicScenarios === [],
        'minimum_frankenphp_ratio' => $dynamicFrankenRatios === [] ? 0 : min($dynamicFrankenRatios),
        'failed_scenarios' => $failedDynamicScenarios,
        'p99_maximum_microseconds' => $maximumDynamicP99Micros,
        'p99_passed' => $dynamicPamSummaries !== [] && $failedP99Scenarios === [],
        'failed_p99_scenarios' => $failedP99Scenarios,
        'zero_errors' => array_sum(array_column($summary, 'errors')) === 0,
    ],
    'measurement_gate' => [
        'required_rounds' => $requiredRounds,
        'maximum_relative_mad' => 0.05,
        'passed' => $unstableRuntimes === [] && $runtimePreflightPassed && $cleanSource,
        'unstable_or_incomplete_runtimes' => $unstableRuntimes,
        'runtime_preflight_passed' => $runtimePreflightPassed,
        'same_php_version' => $samePhpVersion,
        'same_settings' => $sameSettings,
        'settings' => $settings,
        'clean_source_required' => true,
        'clean_source' => $cleanSource,
    ],
    'runtime_identities' => $runtimeIdentities,
];

$encoded = json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
file_put_contents(rtrim($directory, '/').'/report.json', $encoded);
fwrite(STDOUT, $encoded);
