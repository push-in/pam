<?php

declare(strict_types=1);

// pam init offers every package of the source checkout (packages/*) as a path
// repository, each at the first released version of its CHANGELOG.md.
// Run with any PHP >= 8.2 CLI: php c/cli/tests/local-packages-test.php
require dirname(__DIR__) . '/src/autoload.php';

use Pam\Cli\Init\Scaffold;

putenv('PAM_NO_LOCAL_PACKAGES');
$root = dirname(__DIR__, 3);
$method = new ReflectionMethod(Scaffold::class, 'localPackagesRepository');
$repository = $method->invoke(null);
if (!is_array($repository)) {
    fwrite(STDERR, "FAIL no local packages repository from {$root}\n");
    exit(1);
}
$versions = (array) $repository['options']['versions'];
$failures = 0;
$packages = [
    'pushinbr/pam-contracts' => 'contracts', 'pushinbr/nimbus' => 'nimbus', 'pushinbr/pam-http-psr' => 'http-psr',
    'pushinbr/pam-socket' => 'socket', 'pushinbr/pam-http-testing' => 'http-testing',
];
foreach (['admin', 'broadcasting', 'notifications-push', 'notifications-webhook', 'openapi', 'otel', 'profiler',
    'redis', 'sentry', 'socialite', 'tenancy', 'view', 'permission', '2fa', 'audit', 'full'] as $integration) {
    $packages["pushinbr/nimbus-{$integration}"] = "nimbus-{$integration}";
}
foreach ($packages as $name => $directory) {
    $composer = json_decode((string) file_get_contents("{$root}/packages/{$directory}/composer.json"), true);
    preg_match('/^## \[?v?(\d+\.\d+\.\d+)/m', (string) file_get_contents("{$root}/packages/{$directory}/CHANGELOG.md"), $match);
    if (($composer['name'] ?? null) !== $name || ($versions[$name] ?? null) !== ($match[1] ?? false)) {
        fwrite(STDERR, "FAIL {$name}: " . json_encode($versions[$name] ?? null) . "\n");
        $failures++;
    }
}
if (count($versions) !== 21) {
    fwrite(STDERR, 'FAIL expected 21 local packages, got ' . count($versions) . "\n");
    $failures++;
}
echo "local packages: " . count($versions) . " packages\n";
exit($failures > 0 ? 1 : 0);
