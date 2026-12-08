<?php

declare(strict_types=1);

// "Next" after `pam init` lists only the steps that are left. With installs
// (a fake Composer here, which records its calls) it starts the app; with
// --no-install it installs first. Templates whose init needs the real
// packages (web, laravel, desktop, native-ui) are covered by
// tests/templates/gates.sh and, with --no-install, by the cli-a-init-* cases.
$bin = is_link('/proc/self/exe') ? readlink('/proc/self/exe') : PHP_BINARY; // PHP_BINARY: macOS has no /proc
$case = getcwd();
file_put_contents("{$case}/fake-composer.php", <<<'PHP'
<?php
file_put_contents(getenv('FAKE_COMPOSER_LOG'), 'composer ' . implode(' ', array_slice($argv, 1)) . ' in ' . basename(getcwd()) . "\n", FILE_APPEND);
PHP);
$environment = [...getenv(), 'PAM_COMPOSER' => "{$case}/fake-composer.php", 'FAKE_COMPOSER_LOG' => "{$case}/composer.log"];

foreach ([
    ['raw'],
    ['api'],
    ['api', '--socket'],
    ['native'],
    ['product'],
    ['api', '--no-install'],
    ['native', '--no-install'],
] as $index => $entry) {
    [$template, $option] = $entry + [1 => null];
    $directory = "app{$index}";
    $argv = ['init', $directory, '--template', $template, ...($option === null ? [] : [$option]), '--no-interaction'];
    @unlink("{$case}/composer.log");
    $process = proc_open([$bin, ...$argv], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $case, $environment);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    echo '$ pam ', implode(' ', $argv), "\n[exit {$code}]\n";
    echo preg_match('/^  Next +(.+)$/m', $stdout, $next) === 1 ? "Next: {$next[1]}\n" : $stdout . $stderr;
    echo is_file("{$case}/composer.log") ? file_get_contents("{$case}/composer.log") : "no Composer call\n";
    echo "\n";
}
