<?php

declare(strict_types=1);

// Which token `pam self-update` sends to the release API (SelfUpdate::releaseApiToken()).
// GH_TOKEN and GITHUB_TOKEN go only to https://api.github.com; PAM_RELEASE_API_TOKEN goes
// to whichever API is configured. Run with any PHP >= 8.2 CLI:
// php c/cli/tests/self-update-token-test.php
require dirname(__DIR__) . '/src/autoload.php';

$token = new ReflectionMethod(Pam\Cli\Command\SelfUpdate::class, 'releaseApiToken');
$failures = 0;
$cases = 0;

/**
 * @param array<string, string> $environment Variables to set; the others are unset.
 * @param array{0: ?string, 1: string} $expected
 */
$check = static function (string $name, string $api, array $environment, array $expected) use ($token, &$failures, &$cases): void {
    foreach (['PAM_RELEASE_API_TOKEN', 'GH_TOKEN', 'GITHUB_TOKEN'] as $variable) {
        putenv(array_key_exists($variable, $environment) ? "{$variable}={$environment[$variable]}" : $variable);
    }
    $cases++;
    $actual = $token->invoke(null, $api);
    if ($actual !== $expected) {
        $failures++;
        fwrite(STDERR, "FAIL {$name}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
    }
};

$github = 'https://api.github.com/repos/push-in/pam/releases/latest';
$both = ['GH_TOKEN' => 'gh-token', 'GITHUB_TOKEN' => 'github-token'];

$check('GH_TOKEN goes first to GitHub, as in gh', $github, $both, ['gh-token', 'GH_TOKEN']);
$check('GITHUB_TOKEN alone goes to GitHub', $github, ['GITHUB_TOKEN' => 'github-token'], ['github-token', 'GITHUB_TOKEN']);
$check('an empty GH_TOKEN falls through to GITHUB_TOKEN', $github, ['GH_TOKEN' => '', 'GITHUB_TOKEN' => 'github-token'], ['github-token', 'GITHUB_TOKEN']);
$check('an empty GITHUB_TOKEN does not hide GH_TOKEN', $github, ['GITHUB_TOKEN' => '', 'GH_TOKEN' => 'gh-token'], ['gh-token', 'GH_TOKEN']);
$check('no token, no header', $github, [], [null, '']);
$check('only empty tokens, no header', $github, ['GH_TOKEN' => '', 'GITHUB_TOKEN' => '', 'PAM_RELEASE_API_TOKEN' => ''], [null, '']);
$check('PAM_RELEASE_API_TOKEN wins on GitHub too', $github, $both + ['PAM_RELEASE_API_TOKEN' => 'mirror-token'], ['mirror-token', 'PAM_RELEASE_API_TOKEN']);
$check('PAM_RELEASE_API_TOKEN goes to a mirror', 'https://mirror.example.test/pam/latest.json', $both + ['PAM_RELEASE_API_TOKEN' => 'mirror-token'], ['mirror-token', 'PAM_RELEASE_API_TOKEN']);

foreach ([
    'a mirror' => 'https://mirror.example.test/pam/latest.json',
    'a look-alike subdomain' => 'https://api.github.com.example.test/repos/push-in/pam/releases/latest',
    'userinfo before another host' => 'https://api.github.com@example.test/repos/push-in/pam/releases/latest',
    'userinfo with a port' => 'https://api.github.com:443@example.test/latest',
    'a port' => 'https://api.github.com:8443/repos/push-in/pam/releases/latest',
    'a backslash' => 'https://example.test\\@api.github.com/repos/push-in/pam/releases/latest',
    'a fragment' => 'https://example.test#@api.github.com/repos/push-in/pam/releases/latest',
    'GitHub in the path' => 'https://example.test/https://api.github.com/repos/push-in/pam/releases/latest',
    'plain HTTP' => 'http://api.github.com/repos/push-in/pam/releases/latest',
    'another case' => 'https://API.GITHUB.COM/repos/push-in/pam/releases/latest',
    'no path' => 'https://api.github.com',
] as $name => $api) {
    $check("GitHub tokens stay away from {$name}", $api, $both, [null, '']);
}

if ($failures > 0) {
    fwrite(STDERR, "self-update token: {$failures} of {$cases} cases failed\n");
    exit(1);
}
echo "self-update token: {$cases} cases\n";
