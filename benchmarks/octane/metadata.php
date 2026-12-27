<?php

declare(strict_types=1);

$directory = $argv[1] ?? __DIR__.'/results';
$root = dirname(__DIR__, 2);
$command = static function (string $command): string {
    $value = shell_exec($command.' 2>/dev/null');

    return is_string($value) ? trim($value) : '';
};
$read = static function (string $path): ?string {
    $value = @file_get_contents($path);

    return is_string($value) ? trim($value) : null;
};
$pamBinary = getenv('PAM_BENCH_BINARY') ?: $root.'/c/build/bin/pam';
$frankenImage = getenv('PAM_BENCH_FRANKEN_IMAGE') ?: '';
$swooleImage = getenv('PAM_BENCH_SWOOLE_IMAGE') ?: '';
$environment = static function (string $name, string $default): string {
    $value = getenv($name);

    return $value === false || $value === '' ? $default : $value;
};
// Unset or empty is null; "0" (CPU 0) is a cpuset like any other.
$optional = static function (string $name): ?string {
    $value = getenv($name);

    return $value === false || $value === '' ? null : $value;
};
$sourceCommit = $environment(
    'PAM_BENCH_SOURCE_COMMIT',
    $environment('GITHUB_SHA', $command('git -C '.escapeshellarg($root).' rev-parse HEAD')),
);

$metadata = [
    'schema_version' => 1,
    'generated_at' => gmdate(DATE_ATOM),
    'source' => [
        'commit' => $sourceCommit,
        // Tracked files only: CI checks other repositories out inside the
        // workspace (pam-native/), which says nothing about this source.
        'dirty' => $command('git -C '.escapeshellarg($root).' status --porcelain --untracked-files=no') !== '',
        'dirty_scope' => 'tracked_files',
    ],
    'host' => [
        'kernel' => $command('uname -srmo'),
        'cpu' => $command("lscpu | sed -n 's/^Model name:[[:space:]]*//p' | head -1"),
        'logical_cpus' => (int) $command('getconf _NPROCESSORS_ONLN'),
        'governor' => $read('/sys/devices/system/cpu/cpu0/cpufreq/scaling_governor'),
        'turbo_disabled' => $read('/sys/devices/system/cpu/intel_pstate/no_turbo'),
        'load_average' => $read('/proc/loadavg'),
        'memory_bytes' => (int) $command("awk '/MemTotal/ {print \$2 * 1024}' /proc/meminfo"),
    ],
    'tools' => [
        'wrk' => $command('wrk --version | head -1'),
        'docker_server' => $command("docker version --format '{{.Server.Version}}'"),
        'pam_sha256' => is_file($pamBinary) ? hash_file('sha256', $pamBinary) : null,
        'pam_version' => $command(escapeshellarg($pamBinary).' --version'),
        'frankenphp_image' => $frankenImage,
        'frankenphp_image_id' => $frankenImage === '' ? '' : $command(
            'docker image inspect --format '.escapeshellarg('{{.Id}}').' '.escapeshellarg($frankenImage),
        ),
        'frankenphp_dockerfile_sha256' => hash_file('sha256', __DIR__.'/Dockerfile.frankenphp'),
        'openswoole_image' => $swooleImage,
        'openswoole_image_id' => $swooleImage === '' ? '' : $command(
            'docker image inspect --format '.escapeshellarg('{{.Id}}').' '.escapeshellarg($swooleImage),
        ),
        'openswoole_dockerfile_sha256' => hash_file('sha256', __DIR__.'/Dockerfile.openswoole'),
        'frankenphp_match_caddyfile_sha256' => hash_file('sha256', __DIR__.'/Caddyfile'),
        'laravel_octane_version' => $command(
            'php -r '.escapeshellarg('$l = json_decode(file_get_contents($argv[1]), true); foreach ($l["packages"] ?? $l as $p) { if (($p["name"] ?? "") === "laravel/octane") { echo $p["version"]; } }')
            .' '.escapeshellarg($root.'/.pam-octane/vendor/composer/installed.json'),
        ),
        // The driver and fixture under test (benchmarks/octane/fixture.sh).
        'pam_octane_commit' => $command('git -C '.escapeshellarg($root.'/.pam-octane').' rev-parse HEAD'),
    ],
    'parameters' => [
        'workers' => (int) $environment('PAM_BENCH_WORKERS', '1'),
        'threads' => (int) $environment('PAM_BENCH_THREADS', '4'),
        'connections' => (int) $environment('PAM_BENCH_CONNECTIONS', '128'),
        'duration' => $environment('PAM_BENCH_DURATION', '15s'),
        'warmup_duration' => $environment('PAM_BENCH_WARMUP_DURATION', '5s'),
        'rounds' => (int) $environment('PAM_BENCH_ROUNDS', '3'),
        'cooldown_seconds' => (float) $environment('PAM_BENCH_COOLDOWN', '2'),
        'scenario_order' => 'round-rotated with per-scenario warmup',
        'server_cpuset' => $optional('PAM_BENCH_SERVER_CPUSET'),
        'load_cpuset' => $optional('PAM_BENCH_LOAD_CPUSET'),
        'one_cpu_cpuset' => $optional('PAM_BENCH_ONE_CPU_CPUSET'),
        'runtime_order' => preg_split('/\s+/', trim(getenv('PAM_BENCH_RUNTIME_ORDER') ?: '')) ?: [],
        'overload_concurrency' => getenv('PAM_OVERLOAD_CONCURRENCY') === false
            ? null
            : (int) getenv('PAM_OVERLOAD_CONCURRENCY'),
        'php_queue_capacity' => getenv('PAM_OVERLOAD_QUEUE_CAPACITY') === false
            ? null
            : (int) getenv('PAM_OVERLOAD_QUEUE_CAPACITY'),
        'soak_rss_growth_limit_bytes' => getenv('PAM_SOAK_MAX_RSS_GROWTH_BYTES') === false
            ? null
            : (int) getenv('PAM_SOAK_MAX_RSS_GROWTH_BYTES'),
    ],
];

file_put_contents(
    rtrim($directory, '/').'/metadata.json',
    json_encode($metadata, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
);
