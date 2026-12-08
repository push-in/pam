<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

use Pam\Cli\Fail;
use Pam\Cli\Paths;
use Pam\Cli\Process;
use Pam\Cli\Version;

/**
 * Helpers shared by the ship commands, on top of Pam\Cli\{Paths,Process,Version}.
 */
final class Runtime
{
    /** A command failure (PAM-E005, exit 70). */
    public static function fail(string $message): Fail
    {
        return new Fail($message);
    }

    /** A missing script or path (PAM-E001, exit 66). */
    public static function unavailable(string $message): Fail
    {
        return new Fail($message, Fail::SCRIPT_UNAVAILABLE);
    }

    /** The running `pam` binary (the C core). */
    public static function binary(): string
    {
        return Paths::binary();
    }

    /** `<root>` of `<root>/bin/pam`. */
    public static function installRoot(): string
    {
        return Paths::installRoot();
    }

    /** The running PAM version without the `v` prefix, e.g. `2.2.29`. */
    public static function version(): string
    {
        return Version::current();
    }
    /** `x86_64-linux`, as Rust's `ARCH-OS`. */
    public static function target(): string
    {
        return self::arch() . '-' . self::os();
    }

    public static function os(): string
    {
        return match (PHP_OS_FAMILY) {
            'Darwin' => 'macos',
            'Windows' => 'windows',
            default => strtolower(PHP_OS_FAMILY),
        };
    }

    public static function arch(): string
    {
        $machine = php_uname('m');
        return match ($machine) {
            'arm64', 'aarch64' => 'aarch64',
            'amd64', 'x86_64' => 'x86_64',
            default => $machine,
        };
    }

    /**
     * Runs a child with the inherited stdio and returns its exit code.
     *
     * @param list<string> $command
     * @param array<string, string|false>|null $changes environment changes (false removes)
     */
    public static function passthru(array $command, ?string $directory = null, ?array $changes = null): int
    {
        fflush(STDOUT);
        try {
            return Process::run($command, $directory, self::environment($changes));
        } finally {
            self::resync();
        }
    }

    /**
     * Runs a child, capturing at most $limit bytes of stdout and stderr.
     *
     * @param list<string> $command
     * @return array{code: int, stdout: string, stderr: string, truncated: bool}
     */
    public static function capture(array $command, ?string $directory, int $limit, ?array $changes = null): array
    {
        try {
            $result = Process::capture($command, $directory, self::environment($changes), null, $limit + 1);
        } catch (Fail $error) {
            return ['code' => -1, 'stdout' => '', 'stderr' => $error->getMessage(), 'truncated' => false];
        }
        $truncated = strlen($result['stdout']) > $limit || strlen($result['stderr']) > $limit;
        return [
            'code' => $result['code'],
            'stdout' => substr($result['stdout'], 0, $limit),
            'stderr' => substr($result['stderr'], 0, $limit),
            'truncated' => $truncated,
        ];
    }

    /**
     * @param array<string, string|false>|null $changes
     * @return array<string, string>|null
     */
    private static function environment(?array $changes): ?array
    {
        if ($changes === null) {
            return null;
        }
        $environment = Process::environment();
        foreach ($changes as $name => $value) {
            if ($value === false) {
                unset($environment[$name]);
            } else {
                $environment[$name] = $value;
            }
        }
        return $environment;
    }

    /**
     * Re-reads the kernel offsets of STDOUT/STDERR after a child wrote to them.
     *
     * PHP tracks its own position on seekable streams and writes there, so
     * without this the parent overwrites a child's output when stdout is
     * redirected to a regular file.
     */
    public static function resync(): void
    {
        foreach ([STDOUT, STDERR] as $stream) {
            if (stream_get_meta_data($stream)['seekable'] ?? false) {
                @fseek($stream, 0, SEEK_END);
            }
        }
    }

    /** Prints the focused help of `pam help <command>` (stderr, from the C core). */
    public static function focusedHelp(string $command): int
    {
        return Process::printHelp($command) ? 0 : self::passthru([self::binary(), 'help', $command]);
    }
    /** Rust `Path::display` of a path joined to a base, without normalization. */
    public static function join(string $base, string $path): string
    {
        if ($path !== '' && $path[0] === '/') {
            return $path;
        }
        if ($base === '') {
            return $path;
        }
        return rtrim($base, '/') === '' ? '/' . $path : rtrim($base, '/') . '/' . $path;
    }

    /** `std::io::Error` text for the last failed filesystem call. */
    public static function osError(string $path): string
    {
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            return 'No such file or directory (os error 2)';
        }
        if (!is_readable($path)) {
            return 'Permission denied (os error 13)';
        }
        $last = error_get_last();
        return $last['message'] ?? 'I/O error';
    }
}
