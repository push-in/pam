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
 *
 * None of them runs below the release floor without a word (PAM-W003): the
 * cached copy updates itself with `composer self-update` (Composer verifies the
 * signature), an old `composer` on PATH is passed over for a verified download,
 * and $PAM_COMPOSER, the user's explicit choice, only gets the warning (none when
 * it does not tell its version). Offline, the old copy still runs, with the
 * warning.
 */
final class Composer implements Command
{
    private const MAX_SIGNATURE_BYTES = 1024;
    private const MAX_INSTALLER_BYTES = 1048576;

    /**
     * The oldest Composer the CLI runs without a warning: 2.11.4, the current
     * release (2026-12-09). It fixes 11 security issues (GHSA-9hpw-685q-356f
     * among them); older releases also miss earlier fixes such as
     * GHSA-374h-4mh9-7rpm (2.11.3) and CVE-2026-84361 (2.10.3). Ubuntu's
     * composer 2.9.5 is affected by eight advisories that Packagist lists
     * (push-in/pam-team#371). The 2.2 LTS line has no floor of its own: it
     * exists for PHP < 7.2.5, its support ends on 2026-12-31, and PAM runs
     * PHP 8.5 (push-in/pam-team#503).
     */
    public const FLOOR = '2.11.4';

    public const WARNING_OUTDATED = 3;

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

    /**
     * The Composer to run, after the release floor (FLOOR) is enforced.
     *
     * @param (callable(Io, string): void)|null $install downloads and verifies a
     *     Composer into the given path (the network step; tests replace it)
     */
    public static function resolveOrInstall(Io $io, ?callable $install = null): string
    {
        $install ??= self::install(...);
        $override = getenv('PAM_COMPOSER');
        if (is_string($override) && $override !== '') {
            if (!is_file($override)) {
                throw Errors::command("PAM_COMPOSER is not a file: {$override}");
            }
            // A wrapper that does not answer --version gets the benefit of the doubt.
            $version = self::version($override);
            if ($version !== null && self::belowFloor($version)) {
                $io->warn(
                    self::WARNING_OUTDATED,
                    'PAM_COMPOSER ' . $override . ' is ' . self::describe($version) . ', below ' . self::FLOOR . ', which fixes security advisories',
                    'update it with `' . self::selfUpdateCommand($version) . '`, or unset PAM_COMPOSER and let `pam composer` use a verified copy',
                );
            }
            return $override;
        }
        $cached = self::cache() . '/composer.phar';
        if (is_file($cached)) {
            $version = self::version($cached);
            if (self::belowFloor($version)) {
                self::selfUpdate($io, $cached, $version);
            }
            return $cached;
        }
        $candidate = self::onPath();
        if ($candidate === null) {
            $install($io, $cached);
            return $cached;
        }
        $version = self::version($candidate);
        if (!self::belowFloor($version)) {
            return $candidate;
        }
        try {
            $install($io, $cached);
        } catch (\Pam\Cli\Fail $error) {
            $io->warn(
                self::WARNING_OUTDATED,
                "running {$candidate} (" . self::describe($version) . ', below ' . self::FLOOR . '): a verified Composer could not be downloaded (' . $error->getMessage() . ')',
                'update that Composer (`' . self::selfUpdateCommand($version) . '`), or run `pam composer` again online',
            );
            return $candidate;
        }
        $io->warn(
            self::WARNING_OUTDATED,
            "passed over {$candidate} (" . self::describe($version) . ', below ' . self::FLOOR . ") for the verified Composer in {$cached}",
            'update that Composer (`' . self::selfUpdateCommand($version) . "`), or set PAM_COMPOSER={$candidate} to run it anyway",
        );
        return $cached;
    }

    /**
     * What `pam composer` would run, for `pam doctor`: nothing is downloaded or
     * updated. `status` is ok, warn (below the floor, or an unknown version) or
     * missing (a verified copy is downloaded on first use).
     *
     * @return array{source: string, path: string|null, version: string|null, status: string}
     */
    public static function inspect(): array
    {
        $override = getenv('PAM_COMPOSER');
        if (is_string($override) && $override !== '') {
            $version = is_file($override) ? self::version($override) : null;
            return ['source' => 'PAM_COMPOSER', 'path' => $override, 'version' => $version, 'status' => $version !== null && self::belowFloor($version) ? 'warn' : 'ok'];
        }
        $cached = self::cache() . '/composer.phar';
        if (is_file($cached)) {
            $version = self::version($cached);
            return ['source' => 'cache', 'path' => $cached, 'version' => $version, 'status' => self::belowFloor($version) ? 'warn' : 'ok'];
        }
        $candidate = self::onPath();
        if ($candidate !== null) {
            $version = self::version($candidate);
            return ['source' => 'PATH', 'path' => $candidate, 'version' => $version, 'status' => self::belowFloor($version) ? 'warn' : 'ok'];
        }
        return ['source' => 'none', 'path' => null, 'version' => null, 'status' => 'missing'];
    }

    /** Below the release floor; an unknown version counts as below. */
    public static function belowFloor(?string $version): bool
    {
        return $version === null || version_compare($version, self::FLOOR, '<');
    }

    /**
     * The update that reaches the floor. Before 2.3, a plain `self-update`
     * keeps a channel stored in COMPOSER_HOME/update-channel (`2.2` after an
     * install or update with `--2.2`, or `1`): `--2` moves to the current 2.x
     * release and stores that channel.
     */
    public static function selfUpdateCommand(?string $version): string
    {
        return 'composer self-update' . (self::oldLine($version) ? ' --2' : '');
    }

    private static function oldLine(?string $version): bool
    {
        return $version !== null && version_compare($version, '2.3.0-dev', '<');
    }

    /** The version `composer --version` reports, or null when it does not answer. */
    public static function version(string $composer): ?string
    {
        $memo = self::versionMemo($composer);
        if ($memo !== null && is_file($memo['file'])) {
            $line = (string) @file_get_contents($memo['file']);
            if (str_starts_with($line, $memo['key'] . ' ')) {
                return substr($line, strlen($memo['key']) + 1);
            }
        }
        try {
            $result = Proc::capture([Executable::path(), $composer, '--version', '--no-ansi'], null, self::environment(), 65536);
        } catch (\RuntimeException) {
            return null;
        }
        if ($result['code'] !== 0 || preg_match('/\bComposer (?:version )?v?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?)/', $result['stdout'], $match) !== 1) {
            return null;
        }
        if ($memo !== null) {
            @file_put_contents($memo['file'], "{$memo['key']} {$match[1]}");
        }
        return $match[1];
    }

    /**
     * The cached Composer's version, keyed by its size and modification time,
     * so `pam composer` does not start Composer twice on every run; any other
     * Composer is asked each time.
     *
     * @return array{file: string, key: string}|null
     */
    private static function versionMemo(string $composer): ?array
    {
        try {
            $cached = self::cache() . '/composer.phar';
        } catch (\Pam\Cli\Fail) {
            return null;
        }
        clearstatcache(true, $composer);
        $stat = @stat($composer);
        if ($composer !== $cached || $stat === false) {
            return null;
        }
        return ['file' => "{$cached}.version", 'key' => "{$stat['size']}:{$stat['mtime']}"];
    }

    /** `composer self-update` on the cached copy; offline, the old copy runs with PAM-W003. */
    private static function selfUpdate(Io $io, string $cached, ?string $version): void
    {
        $io->errLine('Pam is updating ' . self::describe($version) . ' in ' . $cached . ' to ' . self::FLOOR . ' or later (security fixes) with `' . self::selfUpdateCommand($version) . '`...');
        try {
            // Composer reports the update on its stdout, which belongs to the
            // command the user asked for (`pam composer show --format=json`
            // piped to a file): its lines go to stderr, as PAM's own.
            $channel = self::oldLine($version) ? ['--2'] : [];
            $update = Proc::capture([Executable::path(), $cached, 'self-update', ...$channel, '--no-interaction', '--no-ansi'], null, self::environment());
            $status = $update['code'];
            $io->err($update['stdout'] . $update['stderr']);
        } catch (\RuntimeException $error) {
            $status = 1;
            $io->errLine($error->getMessage());
        }
        $updated = $status === 0 ? self::version($cached) : $version;
        if (self::belowFloor($updated)) {
            $io->warn(
                self::WARNING_OUTDATED,
                'running ' . self::describe($updated) . " from {$cached}, below " . self::FLOOR . ': `composer self-update` did not update it',
                'run `pam composer self-update` once online, or delete ' . $cached . ' to download a verified copy',
            );
        }
    }

    private static function describe(?string $version): string
    {
        return $version === null ? 'Composer of an unknown version' : "Composer {$version}";
    }

    private static function onPath(): ?string
    {
        $path = getenv('PATH');
        foreach (is_string($path) ? explode(':', $path) : [] as $directory) {
            $candidate = ($directory === '' ? '.' : $directory) . '/composer';
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /** @return array<string, string> */
    private static function environment(): array
    {
        $environment = getenv();
        $environment['PAM_COMPOSER_MODE'] = '1';
        return $environment;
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
