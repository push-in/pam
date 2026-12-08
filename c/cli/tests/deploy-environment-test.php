<?php

declare(strict_types=1);

// `pam deploy:remote --init` writes ROOT/shared/.env from .env.example with
// production values and lists what it forced.
// Run with any PHP >= 8.2 CLI: php c/cli/tests/deploy-environment-test.php
require dirname(__DIR__) . '/src/autoload.php';

use Pam\Cli\Ship\RemoteDeploy;

$failures = 0;
$expect = static function (string $label, string $example, string $environment, array $forced) use (&$failures): void {
    $actual = RemoteDeploy::productionEnvironmentFrom($example, static fn (): string => 'KEY');
    if ($actual !== [$environment, $forced]) {
        fwrite(STDERR, "FAIL {$label}: expected " . json_encode([$environment, $forced]) . ', got ' . json_encode($actual) . "\n");
        $failures++;
    }
};

$expect(
    'Laravel defaults become production values',
    "APP_NAME=Laravel\nAPP_ENV=local\nAPP_KEY=\nAPP_DEBUG=true\nLOG_LEVEL=debug\nPAM_ENV=local\n",
    "APP_NAME=Laravel\nAPP_ENV=production\nAPP_KEY=KEY\nAPP_DEBUG=false\nLOG_LEVEL=info\nSESSION_SECURE_COOKIE=true\nPAM_ENV=production\n",
    ['APP_ENV=production', 'APP_DEBUG=false', 'LOG_LEVEL=info', 'SESSION_SECURE_COOKIE=true', 'PAM_ENV=production', 'a new APP_KEY'],
);
$expect(
    'missing APP_ variables are added when the file has APP_ variables',
    "APP_URL=http://localhost\nSESSION_SECURE_COOKIE=false\nLOG_LEVEL=error\n",
    "APP_URL=http://localhost\nSESSION_SECURE_COOKIE=true\nLOG_LEVEL=error\nAPP_KEY=KEY\nAPP_ENV=production\nAPP_DEBUG=false\nPAM_ENV=production\n",
    ['APP_ENV=production', 'APP_DEBUG=false', 'SESSION_SECURE_COOKIE=true', 'PAM_ENV=production', 'a new APP_KEY'],
);
$expect(
    'without APP_ variables only the cookie and PAM_ENV are forced',
    "PAM_PORT=3000\n# APP_DEBUG=true stays a comment\nMY_APP_KEY=kept\n",
    "PAM_PORT=3000\n# APP_DEBUG=true stays a comment\nMY_APP_KEY=kept\nSESSION_SECURE_COOKIE=true\nPAM_ENV=production\n",
    ['SESSION_SECURE_COOKIE=true', 'PAM_ENV=production'],
);
$expect(
    'an empty .env.example',
    '',
    "SESSION_SECURE_COOKIE=true\nPAM_ENV=production\n",
    ['SESSION_SECURE_COOKIE=true', 'PAM_ENV=production'],
);

if ($failures > 0) {
    exit(1);
}
echo "deploy environment: 4 cases\n";
