<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

/**
 * Child processes of the CLI commands.
 *
 * Every child is started here and remembered by PID; stop()/signal() refuse
 * any PID this process did not start. Processes owned by someone else (a
 * manager master found in a state file) are signalled only through
 * Manager\MasterState, which verifies the PID and its start time first.
 * Nothing here ever matches processes by name.
 */
final class Proc
{
    /** @var array<int, true> PIDs started by this process and not yet reaped. */
    private static array $children = [];
    /** @var array<int, resource> proc_open handles of the fallback path. */
    private static array $handles = [];

    /**
     * Starts a child.
     *
     * @param list<string> $argv
     * @param array<string, string>|null $env null inherits this environment
     * @param array<int, string|resource|null> $stdio 0..2: null inherits, a path opens it, a stream is used as is
     * @throws \RuntimeException when the program cannot be started
     */
    public static function spawn(array $argv, ?array $env = null, ?string $cwd = null, array $stdio = [], bool $newSession = false, int $parentDeathSignal = 0): int
    {
        if (function_exists('pam_cli_spawn')) {
            $pid = @pam_cli_spawn($argv, $env, $cwd, $stdio, $newSession, $parentDeathSignal);
            if (!is_int($pid)) {
                $message = error_get_last()['message'] ?? 'unknown error';
                $at = strpos($message, 'cannot ');
                throw new \RuntimeException($at === false ? $message : substr($message, $at));
            }
            self::$children[$pid] = true;
            return $pid;
        }
        return self::spawnFallback($argv, $env, $cwd, $stdio, $newSession);
    }

    /** proc_open() fallback (no pam_cli module): descriptors above 2 may leak into the child. */
    private static function spawnFallback(array $argv, ?array $env, ?string $cwd, array $stdio, bool $newSession): int
    {
        $descriptors = [];
        foreach ([0, 1, 2] as $index) {
            $entry = $stdio[$index] ?? null;
            if ($entry === null) {
                $descriptors[$index] = [STDIN, STDOUT, STDERR][$index];
            } elseif (is_string($entry)) {
                $descriptors[$index] = ['file', $entry, $index === 0 ? 'r' : 'a'];
            } else {
                $descriptors[$index] = $entry;
            }
        }
        if ($newSession && is_executable('/usr/bin/setsid')) {
            $argv = ['/usr/bin/setsid', ...$argv];
        }
        [$argv, $env] = self::preserveEmpty($argv, $env);
        $handle = @proc_open($argv, $descriptors, $pipes, $cwd, $env);
        if ($handle === false) {
            throw new \RuntimeException(Fs::lastError("cannot execute {$argv[0]}"));
        }
        $pid = proc_get_status($handle)['pid'];
        self::$children[$pid] = true;
        self::$handles[$pid] = $handle;
        return $pid;
    }

    /** Drops a child that was reaped elsewhere (pcntl_waitpid(-1) in pamd). */
    public static function forget(int $pid): void
    {
        unset(self::$children[$pid], self::$handles[$pid]);
    }

    public static function owns(int $pid): bool
    {
        return isset(self::$children[$pid]);
    }

    /**
     * Reaps a child. Returns its exit code (128 + signal when killed), or
     * null while it runs (non-blocking) or when it is not ours.
     */
    public static function wait(int $pid, bool $block = false): ?int
    {
        $status = self::waitStatus($pid, $block);
        return $status === null ? null : self::exitCode($status);
    }

    /** Like wait(), but returns the raw wait status (pcntl_wifexited() & co). */
    public static function waitStatus(int $pid, bool $block = false): ?int
    {
        if (!isset(self::$children[$pid])) {
            return null;
        }
        do {
            $result = pcntl_waitpid($pid, $status, $block ? 0 : WNOHANG);
        } while ($result === -1 && pcntl_get_last_error() === PCNTL_EINTR);
        if ($result === 0) {
            return null;
        }
        unset(self::$children[$pid], self::$handles[$pid]);
        return $result === -1 ? 256 : $status;
    }

    /** Rust ExitStatus Display for a raw wait status: "exit status: N" or "signal: N (SIGNAME)". */
    public static function describeWaitStatus(int $status): string
    {
        if (pcntl_wifsignaled($status)) {
            $signal = pcntl_wtermsig($status);
            $name = self::signalName($signal);
            $text = $name === null ? "signal: {$signal}" : "signal: {$signal} ({$name})";
            return ($status & 0x80) !== 0 ? "{$text} (core dumped)" : $text;
        }
        return 'exit status: ' . (pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 1);
    }

    public static function exitCode(int $status): int
    {
        if (pcntl_wifexited($status)) {
            return pcntl_wexitstatus($status);
        }
        if (pcntl_wifsignaled($status)) {
            return 128 + pcntl_wtermsig($status);
        }
        return 1;
    }

    /** Rust ExitStatus Display: "exit status: N" or "signal: N (SIGNAME)". */
    public static function describeStatus(int $code): string
    {
        if ($code > 128 && $code < 160) {
            $signal = $code - 128;
            $name = self::signalName($signal);
            return $name === null ? "signal: {$signal}" : "signal: {$signal} ({$name})";
        }
        return "exit status: {$code}";
    }

    public static function signalName(int $signal): ?string
    {
        return [
            1 => 'SIGHUP', 2 => 'SIGINT', 3 => 'SIGQUIT', 4 => 'SIGILL', 5 => 'SIGTRAP', 6 => 'SIGABRT',
            7 => 'SIGBUS', 8 => 'SIGFPE', 9 => 'SIGKILL', 10 => 'SIGUSR1', 11 => 'SIGSEGV', 12 => 'SIGUSR2',
            13 => 'SIGPIPE', 14 => 'SIGALRM', 15 => 'SIGTERM',
        ][$signal] ?? null;
    }

    /** Signals one of our children; false when the PID is not ours or already reaped. */
    public static function signal(int $pid, int $signal): bool
    {
        return isset(self::$children[$pid]) && posix_kill($pid, $signal);
    }

    /**
     * Stops one of our children: $signal, then SIGKILL after $timeoutSeconds.
     * Returns its exit code, or null when the PID is not ours.
     */
    public static function stop(int $pid, int $signal, float $timeoutSeconds): ?int
    {
        if (!isset(self::$children[$pid])) {
            return null;
        }
        $code = self::wait($pid);
        if ($code !== null) {
            return $code;
        }
        posix_kill($pid, $signal);
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            $code = self::wait($pid);
            if ($code !== null) {
                return $code;
            }
            usleep(25000);
        }
        posix_kill($pid, SIGKILL);
        return self::wait($pid, true);
    }

    /**
     * Runs a child in the foreground with inherited stdio and returns its exit
     * code. SIGINT/SIGTERM/SIGHUP received meanwhile are forwarded to that
     * child only (a terminal Ctrl+C reaches it directly as well).
     *
     * @param list<string> $argv
     * @param array<string, string>|null $env
     */
    public static function foreground(array $argv, ?array $env = null, ?string $cwd = null): int
    {
        $pid = self::spawn($argv, $env, $cwd);
        $async = pcntl_async_signals(true);
        $previous = [];
        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function (int $received) use ($pid): void {
                self::signal($pid, $received);
            });
        }
        try {
            return self::wait($pid, true) ?? 1;
        } finally {
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            pcntl_async_signals($async);
        }
    }

    /**
     * Runs a command to completion and captures its output (bounded).
     *
     * @param list<string> $argv
     * @return array{code: int, stdout: string, stderr: string, truncated: bool}
     */
    public static function capture(array $argv, ?string $cwd = null, ?array $env = null, int $maxBytes = 2097152): array
    {
        $pipes = [];
        [$argv, $env] = self::preserveEmpty($argv, $env);
        $handle = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
        if ($handle === false) {
            throw new \RuntimeException(Fs::lastError("cannot execute {$argv[0]}"));
        }
        $output = [1 => '', 2 => ''];
        $truncated = false;
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        foreach ($open as $pipe) {
            stream_set_blocking($pipe, false);
        }
        while ($open !== []) {
            $read = array_values($open);
            $write = $except = null;
            if (@stream_select($read, $write, $except, null) === false) {
                continue;
            }
            foreach ($open as $index => $pipe) {
                if (!in_array($pipe, $read, true)) {
                    continue;
                }
                $chunk = fread($pipe, 65536);
                if ($chunk === '' || $chunk === false) {
                    if (feof($pipe)) {
                        fclose($pipe);
                        unset($open[$index]);
                    }
                    continue;
                }
                if (strlen($output[1]) + strlen($output[2]) + strlen($chunk) > $maxBytes) {
                    $truncated = true;
                    continue;
                }
                $output[$index] .= $chunk;
            }
        }
        $code = proc_close($handle);
        return ['code' => $code < 0 ? 1 : $code, 'stdout' => $output[1], 'stderr' => $output[2], 'truncated' => $truncated];
    }

    /** /proc/<pid>/stat state letter and start time (clock ticks), or null. */
    public static function linuxStat(int $pid): ?array
    {
        if ($pid <= 0) {
            return null;
        }
        // macOS has no /proc: the C core answers the same line (see watch.c).
        $stat = function_exists('pam_cli_proc_stat') ? pam_cli_proc_stat($pid) : @file_get_contents("/proc/{$pid}/stat");
        if ($stat === false) {
            return null;
        }
        $close = strrpos($stat, ') ');
        if ($close === false) {
            return null;
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 2)));
        if (!isset($fields[19]) || !ctype_digit($fields[19])) {
            return null;
        }
        return ['state' => $fields[0][0] ?? '?', 'start' => (int) $fields[19]];
    }

    /**
     * proc_open() drops variables whose value is empty, so those go through
     * env(1) in front of the command (the same workaround as Pam\Cli\Process).
     * pam_cli_spawn() needs none: it builds envp itself.
     */
    private static function preserveEmpty(array $argv, ?array $env): array
    {
        if ($env === null) {
            return [$argv, null];
        }
        $empty = [];
        foreach ($env as $key => $value) {
            if ((string) $value === '') {
                $empty[] = "{$key}=";
                unset($env[$key]);
            }
        }
        if ($empty === [] || !is_executable('/usr/bin/env')) {
            return [$argv, $env];
        }
        return [['/usr/bin/env', ...$empty, ...$argv], $env];
    }
}
