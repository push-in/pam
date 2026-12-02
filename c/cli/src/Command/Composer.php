<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Errors;
use Pam\Cli\Ops\Executable;
use Pam\Cli\Ops\Proc;

/**
 * `pam composer [arguments...]`: the embedded Composer toolchain (src/composer.rs).
 *
 * Composer comes from $PAM_COMPOSER, the user cache (~/.cache/pam/composer.phar),
 * `composer` on PATH, or a verified download (signature checked by
 * runtime/composer_bootstrap.php). It runs inside PAM with CLI identity
 * (PAM_COMPOSER_MODE=1), in a child process of this CLI.
 */
final class Composer implements Command
{
    private const MAX_SIGNATURE_BYTES = 1024;
    private const MAX_INSTALLER_BYTES = 1048576;

    public static function names(): array
    {
        return ['composer'];
    }

    public function run(array $args, Io $io): int
    {
        return self::execute($args, $io);
    }

    /** composer::run_with_home(): also used by other commands that drive Composer. */
    public static function execute(array $args, Io $io, ?string $composerHome = null): int
    {
        $composer = self::resolveOrInstall($io);
        $environment = getenv();
        $environment['PAM_COMPOSER_MODE'] = '1';
        if ($composerHome !== null) {
            $environment['COMPOSER_HOME'] = $composerHome;
        }
        try {
            return Proc::foreground([Executable::path(), $composer, ...$args], $environment);
        } catch (\RuntimeException $error) {
            throw Errors::command($error->getMessage());
        }
    }

    private static function resolveOrInstall(Io $io): string
    {
        $override = getenv('PAM_COMPOSER');
        if (is_string($override) && $override !== '') {
            if (!is_file($override)) {
                throw Errors::command("PAM_COMPOSER is not a file: {$override}");
            }
            return $override;
        }
        $cached = self::cache() . '/composer.phar';
        if (is_file($cached)) {
            return $cached;
        }
        $path = getenv('PATH');
        foreach (is_string($path) ? explode(':', $path) : [] as $directory) {
            $candidate = ($directory === '' ? '.' : $directory) . '/composer';
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        self::install($io, $cached);
        return $cached;
    }

    private static function cache(): string
    {
        $cache = getenv('XDG_CACHE_HOME');
        if (is_string($cache) && $cache !== '') {
            return "{$cache}/pam";
        }
        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            throw Errors::command('cannot locate the user cache; set XDG_CACHE_HOME');
        }
        return "{$home}/.cache/pam";
    }

    private static function bootstrapSource(): string
    {
        foreach ([
            dirname(PHP_BINARY, 2) . '/share/pam/runtime/composer_bootstrap.php',
            dirname(__DIR__, 4) . '/runtime/composer_bootstrap.php',
        ] as $candidate) {
            $source = @file_get_contents($candidate);
            if (is_string($source) && $source !== '') {
                return $source;
            }
        }
        throw Errors::command('cannot write Composer bootstrap: the PAM runtime composer_bootstrap.php is missing');
    }

    private static function install(Io $io, string $target): void
    {
        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw Errors::command("cannot create Composer cache {$directory}: " . (error_get_last()['message'] ?? 'mkdir failed'));
        }
        if (!@chmod($directory, 0700)) {
            throw Errors::command("cannot secure Composer cache {$directory}: " . (error_get_last()['message'] ?? 'chmod failed'));
        }
        // Per-process names: concurrent bootstraps never verify each other's files.
        $pid = getmypid();
        $bootstrap = "{$directory}/pam-composer-bootstrap-{$pid}.php";
        $signature = "{$directory}/composer-installer-{$pid}.sig";
        $installer = "{$directory}/composer-setup-{$pid}.php";
        $cleanup = static function () use ($bootstrap, $signature, $installer): void {
            @unlink($bootstrap);
            @unlink($signature);
            @unlink($installer);
        };
        if (@file_put_contents($bootstrap, self::bootstrapSource()) === false) {
            throw Errors::command('cannot write Composer bootstrap: ' . (error_get_last()['message'] ?? 'write failed'));
        }
        if (!@chmod($bootstrap, 0600)) {
            $cleanup();
            throw Errors::command('cannot secure Composer bootstrap: ' . (error_get_last()['message'] ?? 'chmod failed'));
        }
        $io->err("Pam is downloading and verifying Composer...\n");
        try {
            self::download('https://composer.github.io/installer.sig', $signature, self::MAX_SIGNATURE_BYTES);
            self::download('https://getcomposer.org/installer', $installer, self::MAX_INSTALLER_BYTES);
            $environment = getenv();
            $environment['PAM_COMPOSER_MODE'] = '1';
            $status = Proc::foreground([Executable::path(), $bootstrap, $target, $signature, $installer], $environment);
        } catch (\RuntimeException $error) {
            $cleanup();
            throw $error instanceof \Pam\Cli\Fail ? $error : Errors::command("cannot run the Composer bootstrap: {$error->getMessage()}");
        }
        $cleanup();
        $status = $status > 255 ? 1 : $status;
        clearstatcache(true, $target);
        if ($status !== 0 || !is_file($target)) {
            throw Errors::command("Composer bootstrap failed with status {$status}");
        }
        if (!@chmod($target, 0600)) {
            throw Errors::command('cannot secure Composer PHAR: ' . (error_get_last()['message'] ?? 'chmod failed'));
        }
        $io->err("Composer installed at {$target}\n");
    }

    private static function download(string $url, string $target, int $maximum): void
    {
        @unlink($target);
        try {
            $result = Proc::capture([
                'curl', '--proto', '=https', '--proto-redir', '=https', '--tlsv1.2',
                '--connect-timeout', '15', '--max-time', '120', '--max-filesize', (string) $maximum,
                '--fail', '--silent', '--show-error', '--location', '--output', $target, $url,
            ]);
        } catch (\RuntimeException $error) {
            throw Errors::command("cannot download Composer bootstrap with curl: {$error->getMessage()}");
        }
        if ($result['code'] !== 0) {
            @unlink($target);
            throw Errors::command('Composer bootstrap download failed with ' . Proc::describeStatus($result['code']) . ': ' . trim($result['stderr']));
        }
        clearstatcache(true, $target);
        $stat = @lstat($target);
        if ($stat === false) {
            throw Errors::command('cannot inspect Composer bootstrap download: ' . (error_get_last()['message'] ?? 'missing'));
        }
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] === 0 || $stat['size'] > $maximum) {
            @unlink($target);
            throw Errors::command('Composer bootstrap download is empty, unsafe, or oversized');
        }
        if (!@chmod($target, 0600)) {
            throw Errors::command('cannot secure Composer bootstrap download: ' . (error_get_last()['message'] ?? 'chmod failed'));
        }
    }
}
