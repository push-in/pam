<?php

declare(strict_types=1);

// Boot cost of a Nimbus worker: autoloader, App with 20 routes, boot(). Each sample
// runs in a fresh PHP process so the numbers are those of a worker that just started.
//
//   php benchmarks/boot.php            20 samples, JSON summary
//   php benchmarks/boot.php --samples=50
//   php -d opcache.enable_cli=1 benchmarks/boot.php --opcache
//       compiles every file of src/ into OPcache and reports the shared memory it takes
//       (the footprint of preloading the whole package).

$root = dirname(__DIR__);
$arguments = isset($_SERVER['argv']) && is_array($_SERVER['argv'])
    ? array_values(array_filter($_SERVER['argv'], is_string(...)))
    : [];

if (in_array('--once', $arguments, true)) {
    $start = hrtime(true);
    require $root . '/vendor/autoload.php';
    $app = new Nimbus\App(discoverPackages: false);
    for ($index = 1; $index <= 20; ++$index) {
        $app->get("/items/{$index}", static fn (): array => ['ok' => true]);
    }
    $app->boot();
    $elapsed = hrtime(true) - $start;
    echo json_encode([
        'nanoseconds' => $elapsed,
        'memory' => memory_get_usage(),
        'peakMemory' => memory_get_peak_usage(),
        'includedFiles' => count(get_included_files()),
    ], JSON_THROW_ON_ERROR), "\n";
    exit(0);
}

if (in_array('--opcache', $arguments, true)) {
    if (!function_exists('opcache_compile_file') || !function_exists('opcache_get_status')) {
        fwrite(STDERR, "Run with -d opcache.enable_cli=1 and the OPcache extension loaded.\n");
        exit(2);
    }
    $before = opcache_get_status(false);
    $files = 0;
    $lines = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }
        opcache_compile_file($file->getPathname());
        ++$files;
        $lines += count(file($file->getPathname()) ?: []);
    }
    $after = opcache_get_status(false);
    $used = static fn (mixed $status): int => is_array($status) && is_array($status['memory_usage'] ?? null)
        && is_int($status['memory_usage']['used_memory'] ?? null) ? $status['memory_usage']['used_memory'] : 0;
    echo json_encode([
        'files' => $files,
        'lines' => $lines,
        'opcacheBytes' => $used($after) - $used($before),
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    exit(0);
}

$samples = 20;
foreach ($arguments as $argument) {
    if (str_starts_with($argument, '--samples=')) {
        $samples = max(3, (int) substr($argument, 10));
    }
}
$results = [];
for ($index = 0; $index < $samples; ++$index) {
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --once');
    $decoded = is_string($output) ? json_decode($output, true) : null;
    if (!is_array($decoded)) {
        fwrite(STDERR, "A boot sample failed.\n");
        exit(1);
    }
    $results[] = $decoded;
}
$column = static fn (string $key): array => array_map(static fn (array $row): int => (int) $row[$key], $results);
$median = static function (array $values): int {
    sort($values);
    return $values[intdiv(count($values), 2)];
};
echo json_encode([
    'samples' => $samples,
    'bootMicrosecondsMedian' => intdiv($median($column('nanoseconds')), 1000),
    'memoryBytesMedian' => $median($column('memory')),
    'peakMemoryBytesMedian' => $median($column('peakMemory')),
    'includedFiles' => $median($column('includedFiles')),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
