<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

use Pam\Cli\Fail;

/**
 * Process-level facts and helpers shared by the ship commands: the running
 * `pam` executable, its version and install root, failures and child
 * processes.
 */
final class Runtime
{
    /** Test hook: the `pam` executable that child gates run (null = this process). */
    public static ?string $executable = null;

    private static ?string $version = null;

    /** A command failure (PAM-E005, exit 70). */
    public static function fail(string $message): Fail
    {
        return new Fail(Fail::COMMAND, $message);
    }

    /** A missing script or path (PAM-E001, exit 66). */
    public static function unavailable(string $message): Fail
    {
        return new Fail(Fail::SCRIPT_UNAVAILABLE, $message);
    }

    /** The `pam` binary running this CLI (the C core in production). */
    public static function executable(): string
    {
        if (self::$executable !== null) {
            return self::$executable;
        }
        $self = @readlink('/proc/self/exe');
        if (is_string($self) && $self !== '') {
            return self::$executable = $self;
        }
        return self::$executable = PHP_BINARY !== '' ? PHP_BINARY : 'pam';
    }

    /** The real binary of this process (not a test wrapper). */
    public static function binary(): string
    {
        $self = @readlink('/proc/self/exe');
        if (is_string($self) && $self !== '') {
            return $self;
        }
        if (PHP_BINARY === '') {
            throw self::fail('cannot locate the Pam executable');
        }
        return PHP_BINARY;
    }

    /** `<root>` of `<root>/bin/pam`. */
    public static function installRoot(): string
    {
        return dirname(self::binary(), 2);
    }

    /** The running PAM version without the `v` prefix, e.g. `3.0.0`. */
    public static function version(): string
    {
        if (self::$version !== null) {
            return self::$version;
        }
        if (defined('Pam\\Cli\\VERSION')) {
            return self::$version = (string) constant('Pam\\Cli\\VERSION');
        }
        $output = self::capture([self::binary(), '--version'], null, 1024);
        if ($output['code'] === 0 && preg_match('/^pam (\S+)\s*$/', $output['stdout'], $match) === 1) {
            return self::$version = $match[1];
        }
        throw self::fail('cannot determine the running PAM version');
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
     * @param array<string, string|false>|null $environment changes to apply (false removes)
     */
    public static function passthru(array $command, ?string $directory = null, ?array $environment = null): int
    {
        $process = self::open($command, [STDIN, STDOUT, STDERR], $pipes, $directory, $environment);
        if (!is_resource($process)) {
            throw self::fail('cannot run ' . $command[0]);
        }
        $status = proc_close($process);
        self::resync();
        return self::exitCode($status);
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

    /**
     * Runs a child, capturing at most $limit bytes of stdout and stderr.
     *
     * @param list<string> $command
     * @param array<string, string|false>|null $environment
     * @return array{code: int, stdout: string, stderr: string, truncated: bool}
     */
    public static function capture(array $command, ?string $directory, int $limit, ?array $environment = null): array
    {
        $process = self::open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $directory,
            $environment,
        );
        if (!is_resource($process)) {
            return ['code' => -1, 'stdout' => '', 'stderr' => 'cannot start ' . $command[0], 'truncated' => false];
        }
        $buffers = [1 => '', 2 => ''];
        $truncated = false;
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        while ($open !== []) {
            $read = array_values($open);
            $write = $except = null;
            if (@stream_select($read, $write, $except, 30) === false) {
                break;
            }
            foreach ($open as $index => $pipe) {
                $chunk = fread($pipe, 65536);
                if ($chunk === false || ($chunk === '' && feof($pipe))) {
                    fclose($pipe);
                    unset($open[$index]);
                    continue;
                }
                $room = $limit - strlen($buffers[$index]);
                if (strlen($chunk) > $room) {
                    $truncated = true;
                    $chunk = substr($chunk, 0, max(0, $room));
                }
                $buffers[$index] .= $chunk;
            }
        }
        return [
            'code' => self::exitCode(proc_close($process)),
            'stdout' => $buffers[1],
            'stderr' => $buffers[2],
            'truncated' => $truncated,
        ];
    }

    private static function exitCode(int $status): int
    {
        return $status < 0 ? 70 : $status;
    }

    /**
     * proc_open() with environment changes (false removes a variable).
     *
     * The changes are applied to this process and inherited by the child, as
     * proc_open() drops empty values from an explicit environment array.
     *
     * @param list<string> $command
     * @param array<string, string|false>|null $changes
     * @return resource|false
     */
    public static function open(array $command, array $descriptors, ?array &$pipes, ?string $directory, ?array $changes)
    {
        $previous = [];
        foreach ($changes ?? [] as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($value === false ? $name : "{$name}={$value}");
        }
        try {
            return @proc_open($command, $descriptors, $pipes, $directory);
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    /** Prints the focused help of `pam help <command>` (stderr, from the C core). */
    public static function focusedHelp(string $command): int
    {
        return self::passthru([self::executable(), 'help', $command]);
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
