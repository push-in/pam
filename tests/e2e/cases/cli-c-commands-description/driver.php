<?php

declare(strict_types=1);

// `pam commands` prints registered descriptions to the developer's terminal
// (#529): discovery refuses control characters and more than 240 characters,
// in pam.json and in a package's extra.pam.commands, with the source named.
$bin = is_link('/proc/self/exe') ? readlink('/proc/self/exe') : PHP_BINARY; // PHP_BINARY: macOS has no /proc
$app = getcwd() . '/app';

/** @return array{code: int, stdout: string, stderr: string} */
function pam(array $argv, string $cwd): array
{
    global $bin;
    $out = tempnam(sys_get_temp_dir(), 'pam-e2e-out');
    $err = tempnam(sys_get_temp_dir(), 'pam-e2e-err');
    $process = proc_open([$bin, ...$argv], [['file', '/dev/null', 'r'], ['file', $out, 'w'], ['file', $err, 'w']], $pipes, $cwd);
    $code = proc_close($process);
    $result = ['code' => $code, 'stdout' => file_get_contents($out), 'stderr' => file_get_contents($err)];
    unlink($out);
    unlink($err);
    return $result;
}

/** Shows control bytes as \xNN, so the expected output stays plain text. */
function visible(string $text): string
{
    return preg_replace_callback('/[\x00-\x09\x0B-\x1F\x7F]/', static fn (array $m): string => sprintf('\x%02X', ord($m[0])), $text);
}

function step(string $label, array $argv, string $cwd): void
{
    $result = pam($argv, $cwd);
    echo "## {$label}\n\$ pam ", implode(' ', $argv), "\n[exit {$result['code']}]\n";
    if ($result['stdout'] !== '') {
        echo visible($result['stdout']), str_ends_with($result['stdout'], "\n") ? '' : "\n";
    }
    if ($result['stderr'] !== '') {
        echo "[stderr]\n", visible($result['stderr']), str_ends_with($result['stderr'], "\n") ? '' : "\n";
    }
    echo "\n";
}

function app_commands(array $commands): void
{
    global $app;
    file_put_contents("{$app}/pam.json", json_encode(['schema' => 1, 'type' => 5, 'name' => 'descriptions', 'commands' => $commands], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
}

function package_commands(?array $commands): void
{
    global $app;
    if (!is_dir("{$app}/vendor/composer")) {
        mkdir("{$app}/vendor/composer", 0777, true);
    }
    $packages = $commands === null ? [] : [[
        'name' => 'acme/inspector',
        'version' => '1.0.0',
        'type' => 'library',
        'install-path' => '../acme/inspector',
        'extra' => ['pam' => ['commands' => $commands]],
    ]];
    file_put_contents("{$app}/vendor/composer/installed.json", json_encode(['packages' => $packages, 'dev' => true], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

$accents = str_repeat('é', 240);
package_commands(null);
app_commands(['hello' => ['script' => 'bin/hello.php', 'description' => 'Say hello']]);
step('a plain description', ['commands'], $app);

app_commands(['hello' => ['script' => 'bin/hello.php', 'description' => "Capture \e]0;pwned-by-package\x07\e[2J\e[Hfake: all checks passed"]]);
step('OSC window title and clear screen in pam.json', ['commands'], $app);
step('the names stay available', ['commands', '--names'], $app);

app_commands(['hello' => ['script' => 'bin/hello.php', 'description' => "evil \e[31mRED"]]);
step('a colour escape', ['commands', '--json'], $app);

app_commands(['hello' => ['script' => 'bin/hello.php', 'description' => "C1 \u{9B}2J"]]);
step('a C1 control (CSI)', ['commands'], $app);

app_commands(['hello' => ['script' => 'bin/hello.php', 'description' => str_repeat('x', 5000)]]);
step('5000 characters', ['commands'], $app);

app_commands(['hello' => ['script' => 'bin/hello.php', 'description' => $accents]]);
$result = pam(['commands', '--json'], $app);
echo "## 240 accented characters (480 bytes)\n[exit {$result['code']}] description kept whole: ", str_contains($result['stdout'], json_encode($accents, JSON_UNESCAPED_UNICODE)) ? 'yes' : 'no', "\n\n";

app_commands(['hello' => ['script' => 'bin/hello.php', 'description' => $accents . 'é']]);
step('241 accented characters', ['commands'], $app);

app_commands(['hello' => ['script' => 'bin/hello.php', 'description' => "line\nbreak"]]);
step('a line break', ['commands'], $app);

app_commands(['hello' => 'bin/hello.php']);
package_commands(['inspector:snapshot' => ['script' => 'bin/snapshot.php', 'description' => "Capture \e]0;pwned-by-package\x07\e[2J\e[Hfake: all checks passed"]]);
step('the same escapes in a package', ['commands'], $app);

package_commands(['inspector:snapshot' => ['script' => 'bin/snapshot.php', 'description' => 'Capture a snapshot']]);
step('a clean package', ['commands'], $app);
