<?php

declare(strict_types=1);

namespace Pam\Cli\Doctor;

use Pam\Cli\Command\Composer as ComposerCommand;
use Pam\Cli\Composer;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Paths;
use Pam\Cli\Process;

/**
 * The human doctor audit (port of src/doctor.rs). Runs inside the tooling
 * PHP, which is the same embedded engine the target would run on; the
 * target's Composer autoloader is loaded first, as the Rust runtime did.
 */
final class Diagnostics
{
    private const CLI_SOURCE = <<<'PHP'

$extensions = get_loaded_extensions();
sort($extensions);
echo json_encode([
    'phpVersion' => PHP_VERSION,
    'phpVersionId' => PHP_VERSION_ID,
    'zts' => (bool) PHP_ZTS,
    'debug' => (bool) PHP_DEBUG,
    'integerSize' => PHP_INT_SIZE,
    'iniLoaded' => php_ini_loaded_file() ?: null,
    'extensions' => $extensions,
], JSON_THROW_ON_ERROR);

PHP;

    private bool $failed = false;

    public function __construct(private readonly Io $io)
    {
    }

    /** Prints the audit for $target (absolute path); returns 0 when healthy, else 1. */
    public function run(string $target): int
    {
        $composer = Composer::discover($target);
        if ($composer !== null && is_file($composer['autoload'])) {
            self::requireAutoload($composer['autoload']);
        }
        $embed = self::embedInfo();
        $io = $this->io;

        $io->line($io->brand('PAM / SYSTEM DIAGNOSTICS'));
        $io->line($io->rule());
        $io->line($io->status('ok', "PHP Embed version: {$embed['phpVersion']}"));
        $io->line($io->status('info', "Embed SAPI: {$embed['sapi']}"));
        $io->line($io->status('info', "Zend Engine: {$embed['zendVersion']}"));
        $io->line($io->status('info', 'Embed php.ini: ' . ($embed['iniLoaded'] ?? 'none')));
        $io->line($io->status('info', 'Embed scanned INI files: ' . count($embed['iniScanned'])));
        if (ExtensionProfile::everyExtensionBuiltIn()) {
            $io->line($io->status('warn', '[PAM-W001] PHP extension isolation (--php-extension, the extension profile) has no effect on this build: every extension is built in. Harden workers with disable_functions in PAM_PHP_INI_SCAN_DIR.'));
        }
        $io->line($io->status('info', sprintf(
            'Xdebug=%s · OPcache=%s',
            self::bool($embed['xdebugLoaded']),
            self::bool($embed['opcacheLoaded']),
        )));

        try {
            $cli = self::cliInfo();
        } catch (Fail $error) {
            $cli = null;
            $io->line($io->status('info', "PHP CLI comparison unavailable: {$error->getMessage()}. Pam uses PHP Embed directly."));
        }
        if ($cli !== null) {
            $this->optional(
                $embed['phpVersionId'] === $cli['phpVersionId'],
                "Optional CLI comparison: Embed {$embed['phpVersion']} / CLI {$cli['phpVersion']}",
            );
            $this->optional(
                $embed['zts'] === $cli['zts'],
                sprintf('Optional CLI thread safety: Embed ZTS=%s / CLI ZTS=%s', self::bool($embed['zts']), self::bool($cli['zts'])),
            );
            $this->optional(
                $embed['debug'] === $cli['debug'],
                sprintf('Optional CLI debug build: Embed=%s / CLI=%s', self::bool($embed['debug']), self::bool($cli['debug'])),
            );
            $this->optional(
                $embed['integerSize'] === $cli['integerSize'],
                "Optional CLI integer size: Embed={$embed['integerSize']} bytes / CLI={$cli['integerSize']} bytes",
            );
            $io->line($io->status('info', 'CLI php.ini: ' . ($cli['iniLoaded'] ?? 'none')));

            $embedExtensions = self::set($embed['extensions']);
            $cliExtensions = self::set($cli['extensions']);
            $missing = array_values(array_diff($cliExtensions, $embedExtensions));
            $extra = array_values(array_diff($embedExtensions, $cliExtensions));
            $this->optional(
                $missing === [],
                $missing === []
                    ? 'Optional CLI comparison: Embed covers every CLI extension'
                    : 'Optional CLI extensions missing in Embed: ' . implode(', ', $missing),
            );
            if ($extra !== []) {
                $io->line($io->status('info', 'Embed-only extensions: ' . implode(', ', $extra)));
            }
        }

        if ($composer !== null) {
            $io->line($io->status('info', "Composer root: {$composer['root']}"));
            $io->line($io->status('info', "Composer vendor directory: {$composer['vendor']}"));
            $this->check(is_file($composer['autoload']), "Composer autoload: {$composer['autoload']}");
            $platformCheck = is_file($composer['vendor'] . '/composer/platform_check.php');
            $this->check(
                $embed['composerAutoloaded'],
                $platformCheck
                    ? 'Composer autoloader and generated platform check loaded inside Embed'
                    : 'Composer autoloader loaded inside Embed',
            );
            if (!$platformCheck) {
                $io->line($io->status('info', 'Composer has no generated platform check; run `pam composer check-platform-reqs`.'));
            }
        } else {
            $io->line($io->status('info', 'Composer project: not found'));
        }
        $this->composerToolchain();
        return $this->failed ? 1 : 0;
    }

    /** The Composer `pam composer` runs, against the release floor (PAM-W003); never fails the audit. */
    private function composerToolchain(): void
    {
        $io = $this->io;
        try {
            $toolchain = ComposerCommand::inspect();
        } catch (Fail $error) {
            $io->line($io->status('info', "Composer toolchain: unknown ({$error->getMessage()})"));
            return;
        }
        $version = $toolchain['version'] === null ? 'of an unknown version' : $toolchain['version'];
        $where = "{$toolchain['source']}: {$toolchain['path']}";
        if ($toolchain['status'] === 'missing') {
            $io->line($io->status('info', 'Composer toolchain: none yet; `pam composer` downloads a verified copy on first use'));
        } elseif ($toolchain['status'] === 'ok') {
            $io->line($io->status('ok', "Composer toolchain: {$version} ({$where})"));
        } else {
            $next = match ($toolchain['source']) {
                'cache' => '`pam composer` updates it with `composer self-update`',
                'PATH' => '`pam composer` passes it over for a verified copy',
                default => 'update it (`' . ComposerCommand::selfUpdateCommand($toolchain['version']) . '`), or unset PAM_COMPOSER',
            };
            $io->line($io->status('warn', sprintf(
                '[PAM-W%03d] Composer toolchain: %s (%s) is below %s, which fixes security advisories; %s',
                ComposerCommand::WARNING_OUTDATED,
                $version,
                $where,
                ComposerCommand::FLOOR,
                $next,
            )));
        }
    }

    /** @return array<string, mixed> the Pam\Internal\Runtime::runtimeInfo() document */
    public static function embedInfo(): array
    {
        try {
            $info = json_decode(\Pam\Internal\Runtime::runtimeInfo(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            throw new Fail("invalid runtime information from PHP: {$error->getMessage()}", Fail::DOCTOR);
        }
        return $info;
    }

    /** @return array<string, mixed> */
    private static function cliInfo(): array
    {
        $php = self::findExecutable('php');
        if ($php === null) {
            throw new Fail('cannot execute the PHP CLI: No such file or directory (os error 2)');
        }
        $environment = Process::environment();
        unset($environment['PHPRC']);
        $environment['PHP_INI_SCAN_DIR'] = '';
        // Away from the project: when `php` is PAM's own launcher, `-r` preloads
        // the Composer autoloader of the working directory, and its platform
        // check fails with `-n`.
        $output = Process::capture([$php, '-n', '-r', self::CLI_SOURCE], '/', $environment);
        if ($output['code'] !== 0) {
            throw new Fail("PHP CLI inspection failed: {$output['stderr']}");
        }
        $info = json_decode($output['stdout'], true);
        if (!is_array($info) || !isset($info['phpVersion'], $info['phpVersionId'], $info['integerSize'])
            || !is_bool($info['zts'] ?? null) || !is_bool($info['debug'] ?? null) || !is_array($info['extensions'] ?? null)) {
            throw new Fail('invalid information from PHP CLI: ' . (json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : 'unexpected document'));
        }
        return $info;
    }

    private static function findExecutable(string $name): ?string
    {
        // The runtime puts <root>/bin first on PATH, where `php` is pam
        // itself: that is not a host PHP CLI to compare against (the Rust
        // binary only searched the caller's PATH).
        $self = array_filter([realpath(Paths::binary()), realpath(Paths::installRoot() . '/bin/pam')]);
        foreach (explode(':', (string) getenv('PATH')) as $directory) {
            $candidate = ($directory === '' ? '.' : $directory) . '/' . $name;
            if (is_file($candidate) && is_executable($candidate) && !in_array(realpath($candidate), $self, true)) {
                return $candidate;
            }
        }
        return null;
    }

    private static function requireAutoload(string $autoload): void
    {
        try {
            (static function (string $file): void {
                require_once $file;
            })($autoload);
        } catch (\Throwable $error) {
            throw new Fail("Composer autoload failed: {$error->getMessage()}", Fail::DOCTOR);
        }
    }

    /** @param list<string> $values sorted unique values (byte order, as a BTreeSet) */
    private static function set(array $values): array
    {
        $values = array_values(array_unique(array_map('strval', $values)));
        sort($values, SORT_STRING);
        return $values;
    }

    private static function bool(mixed $value): string
    {
        return $value ? 'true' : 'false';
    }

    private function check(bool $passed, string $message): void
    {
        $this->io->line($this->io->status($passed ? 'ok' : 'fail', $message));
        $this->failed = $this->failed || !$passed;
    }

    private function optional(bool $passed, string $message): void
    {
        $this->io->line($this->io->status($passed ? 'ok' : 'warn', $message));
    }
}
