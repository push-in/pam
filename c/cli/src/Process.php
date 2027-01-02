<?php

declare(strict_types=1);

namespace Pam\Cli;

/** Child processes without a shell (argv arrays only). */
final class Process
{
    /**
     * Prints the focused `pam help <command>` text from this process
     * (pam_cli_help, C core); false when it is not available, so the caller
     * runs `pam help <command>` instead.
     */
    public static function printHelp(string $command): bool
    {
        if (!function_exists('pam_cli_help')) {
            return false;
        }
        fflush(STDOUT);
        fflush(STDERR);
        return pam_cli_help($command);
    }

    /** The current environment as a map. */
    public static function environment(): array
    {
        $environment = getenv();
        return is_array($environment) ? $environment : [];
    }

    /**
     * Runs a command with inherited stdio and waits for it.
     *
     * The child inherits descriptors 0, 1 and 2 as they are: passing STDIN,
     * STDOUT and STDERR in the descriptor spec would make proc_open() seek each
     * one back to the position of its PHP stream first (php_stream_cast()), so
     * with output redirected to a file every child would write from the start
     * of it, over what this process and the previous children wrote.
     *
     * @param list<string> $argv
     * @param array<string, string>|null $environment full environment (null = inherit)
     */
    public static function run(array $argv, ?string $cwd = null, ?array $environment = null, ?string $failure = null): int
    {
        [$argv, $environment] = self::preserveEmpty($argv, $environment);
        $process = @proc_open(
            $argv,
            [],
            $pipes,
            $cwd,
            $environment,
        );
        if (!is_resource($process)) {
            throw new Fail(($failure ?? "cannot run {$argv[0]}") . ': ' . Paths::lastError());
        }
        return self::exitCode(proc_close($process));
    }

    /**
     * Runs a command and captures its output (bounded by $limit bytes per stream).
     *
     * @param list<string> $argv
     * @param array<string, string>|null $environment
     * @return array{code: int, stdout: string, stderr: string}
     */
    public static function capture(array $argv, ?string $cwd = null, ?array $environment = null, ?string $stdin = null, int $limit = 16 * 1024 * 1024): array
    {
        [$argv, $environment] = self::preserveEmpty($argv, $environment);
        $process = @proc_open(
            $argv,
            [0 => $stdin === null ? ['file', '/dev/null', 'r'] : ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $environment,
        );
        if (!is_resource($process)) {
            throw new Fail("cannot run {$argv[0]}: " . Paths::lastError());
        }
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
        }
        $output = [1 => '', 2 => ''];
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        foreach ($open as $stream) {
            stream_set_blocking($stream, false);
        }
        while ($open !== []) {
            $read = array_values($open);
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) === false) {
                break;
            }
            foreach ($open as $index => $stream) {
                $chunk = fread($stream, 65536);
                if ($chunk !== false && $chunk !== '' && strlen($output[$index]) < $limit) {
                    $output[$index] .= substr($chunk, 0, $limit - strlen($output[$index]));
                }
                if (feof($stream)) {
                    fclose($stream);
                    unset($open[$index]);
                }
            }
        }
        return ['code' => self::exitCode(proc_close($process)), 'stdout' => $output[1], 'stderr' => $output[2]];
    }

    /**
     * Replaces this process with $program (execve). Returns only on failure,
     * as a Fail; stdio, PID and signals stay with the new program.
     *
     * @param list<string> $arguments
     * @param array<string, string> $environment
     */
    public static function replace(string $program, array $arguments, array $environment, ?string $failure = null): int
    {
        if (function_exists('pcntl_exec')) {
            fflush(STDOUT);
            @pcntl_exec($program, $arguments, $environment);
            throw new Fail(($failure ?? "cannot execute {$program}") . ': ' . (function_exists('pcntl_strerror') ? pcntl_strerror(pcntl_get_last_error()) . ' (os error ' . pcntl_get_last_error() . ')' : 'exec failed'));
        }
        return self::run([$program, ...$arguments], null, $environment, $failure);
    }

    /**
     * proc_open() silently drops variables whose value is empty (PHP_INI_SCAN_DIR=''
     * matters), so those are set through env(1) in front of the command.
     *
     * @return array{0: list<string>, 1: array<string, string>|null}
     */
    private static function preserveEmpty(array $argv, ?array $environment): array
    {
        if ($environment === null) {
            return [$argv, null];
        }
        $empty = [];
        foreach ($environment as $key => $value) {
            if ((string) $value === '') {
                $empty[] = "{$key}=";
                unset($environment[$key]);
            }
        }
        if ($empty === [] || !is_executable('/usr/bin/env')) {
            return [$argv, $environment];
        }
        return [['/usr/bin/env', ...$empty, ...$argv], $environment];
    }

    private static function exitCode(int $status): int
    {
        return $status < 0 ? 1 : $status & 0xff;
    }
}
