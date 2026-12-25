<?php

declare(strict_types=1);

namespace Pam\Task {
    use Pam\Async\Future;
    use Pam\Async\NativeOperation;
    use Pam\Async\OperationKind;
    use Pam\Internal\Duration;
    use function Pam\Async\delay;
    use function Pam\Async\streamCall;

    enum ProcessExitKind: int
    {
        case Exited = 1;
        case TimedOut = 2;
        case Signalled = 3;
    }

    final readonly class ProcessResult
    {
        public function __construct(
            public ProcessExitKind $kind,
            public int $exitCode,
            public string $stdout,
            public string $stderr,
            public float $duration,
            public bool $stdoutTruncated = false,
            public bool $stderrTruncated = false,
        ) {
        }

        public function successful(): bool
        {
            return $this->kind === ProcessExitKind::Exited && $this->exitCode === 0;
        }
    }

    /**
     * Runs commands in child processes; a timeout kills the whole tree, not
     * only the direct child.
     *
     * On the request Fiber the child is spawned by the runtime's native
     * process operation (the one behind Pam\Process\Command): it gets its own
     * process group before exec, the timeout signals the group, and whatever
     * the command leaves in the group dies when it exits.
     *
     * Elsewhere (futures, CLI scripts) the child stays in the caller's process
     * group, so Ctrl+C and a closed terminal still reach it like any job. On
     * timeout the pool signals the child and every descendant it can find
     * (/proc on Linux, ps(1) elsewhere), including the ones the child's exit
     * re-parents during the grace period.
     */
    final class ProcessPool
    {
        /** Limits of the native process operation (c/src/ops_process.c). */
        private const NATIVE_MAX_BYTES = 64 * 1024 * 1024;
        private const NATIVE_MAX_ARGUMENTS = 4096;
        private const NATIVE_MAX_GRACE_MS = 600_000;

        private int $activeProcesses = 0;

        public function __construct(
            private readonly int $maxWorkers = 4,
            private readonly int $maxOutputBytes = 8 * 1024 * 1024,
            private readonly float $terminationGrace = 0.25,
        ) {
            if ($maxWorkers < 1 || $maxWorkers > 256) {
                throw new \InvalidArgumentException('ProcessPool maxWorkers must be between 1 and 256.');
            }
            if ($maxOutputBytes < 1) {
                throw new \InvalidArgumentException('ProcessPool maxOutputBytes must be positive.');
            }
            if ($terminationGrace < 0) {
                throw new \InvalidArgumentException('ProcessPool terminationGrace cannot be negative.');
            }
        }

        /** @param list<string> $command */
        public function submit(array $command, string $stdin = '', float $timeout = 30.0): Future
        {
            return new Future(fn (): ProcessResult => $this->run($command, $stdin, $timeout));
        }

        /** @param list<string> $command */
        public function run(array $command, string $stdin = '', float $timeout = 30.0): ProcessResult
        {
            if ($command === [] || $timeout <= 0) {
                throw new \InvalidArgumentException('A command and positive timeout are required.');
            }
            foreach ($command as $argument) {
                if (str_contains($argument, "\0")) {
                    throw new \InvalidArgumentException('Process arguments must be strings without NUL bytes.');
                }
            }

            $started = microtime(true);
            $deadline = $started + $timeout;
            while ($this->activeProcesses >= $this->maxWorkers) {
                if (microtime(true) >= $deadline) {
                    return new ProcessResult(
                        ProcessExitKind::TimedOut,
                        -1,
                        '',
                        'Process timed out while waiting for an execution slot.',
                        microtime(true) - $started,
                    );
                }
                delay(0.001);
            }
            ++$this->activeProcesses;

            try {
                if ($this->nativeEligible($command, $stdin)) {
                    $result = $this->executeNative($command, $stdin, $started, $deadline);
                    if ($result !== null) {
                        return $result;
                    }
                }
                return $this->execute($command, $stdin, $started, $deadline);
            } finally {
                --$this->activeProcesses;
            }
        }

        /** @param list<string> $command */
        private function nativeEligible(array $command, string $stdin): bool
        {
            return NativeOperation::available()
                && $this->maxOutputBytes <= self::NATIVE_MAX_BYTES
                && strlen($stdin) <= self::NATIVE_MAX_BYTES
                && count($command) <= self::NATIVE_MAX_ARGUMENTS
                && $this->terminationGrace * 1000 <= self::NATIVE_MAX_GRACE_MS;
        }

        /**
         * Returns null when the runtime has no slot for another native process,
         * before anything was started; the caller then uses proc_open.
         *
         * @param list<string> $command
         */
        private function executeNative(array $command, string $stdin, float $started, float $deadline): ?ProcessResult
        {
            try {
                $result = NativeOperation::execute(OperationKind::Process, [
                    'arguments' => $command,
                    'stdin' => base64_encode($stdin),
                    'maxOutputBytes' => $this->maxOutputBytes,
                    'terminationGraceMs' => Duration::millis($this->terminationGrace),
                    'drainOverflow' => true,
                ], max(0.001, $deadline - microtime(true)));
            } catch (\RuntimeException $error) {
                $message = $error->getMessage();
                if ($message === 'too many native processes are running') {
                    return null;
                }
                if (str_starts_with($message, 'cannot start ')) {
                    throw new \RuntimeException('Unable to start isolated process.', 0, $error);
                }
                throw $error;
            }
            if (!is_array($result)) {
                throw new \RuntimeException('The native process runner returned an invalid result.');
            }
            $stdout = base64_decode(is_string($result['stdout'] ?? null) ? $result['stdout'] : '', true);
            $stderr = base64_decode(is_string($result['stderr'] ?? null) ? $result['stderr'] : '', true);
            if ($stdout === false || $stderr === false) {
                throw new \RuntimeException('The native process runner returned invalid output.');
            }
            return new ProcessResult(
                ProcessExitKind::from(is_int($result['kind'] ?? null) ? $result['kind'] : 1),
                is_int($result['exitCode'] ?? null) ? $result['exitCode'] : -1,
                $stdout,
                $stderr,
                microtime(true) - $started,
                ($result['stdoutTruncated'] ?? false) === true,
                ($result['stderrTruncated'] ?? false) === true,
            );
        }

        /** @param list<string> $command */
        private function execute(array $command, string $stdin, float $started, float $deadline): ProcessResult
        {
            $pipes = [];
            $process = proc_open(
                $command,
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes,
                null,
                null,
                ['bypass_shell' => true],
            );
            if (!is_resource($process)) {
                throw new \RuntimeException('Unable to start isolated process.');
            }
            foreach ($pipes as $pipe) {
                stream_set_blocking($pipe, false);
            }
            $stdout = '';
            $stderr = '';
            $stdoutTruncated = false;
            $stderrTruncated = false;
            $kind = ProcessExitKind::Exited;
            $knownExitCode = -1;
            $stdinOffset = 0;
            $pid = proc_get_status($process)['pid'];

            try {
                while (true) {
                    $status = proc_get_status($process);
                    $this->drain($pipes[1], $stdout, $stdoutTruncated);
                    $this->drain($pipes[2], $stderr, $stderrTruncated);

                    if (is_resource($pipes[0])) {
                        if ($stdinOffset >= strlen($stdin)) {
                            fclose($pipes[0]);
                        } else {
                            [$written] = streamCall(
                                static fn () => fwrite($pipes[0], substr($stdin, $stdinOffset, 16 * 1024)),
                            );
                            if (is_int($written) && $written > 0) {
                                $stdinOffset += $written;
                            }
                        }
                    }

                    if (!$status['running']) {
                        $knownExitCode = (int) $status['exitcode'];
                        if ($status['signaled']) {
                            $kind = ProcessExitKind::Signalled;
                        }
                        break;
                    }
                    if (microtime(true) >= $deadline) {
                        $kind = ProcessExitKind::TimedOut;
                        // Snapshot the tree first: once the child exits, its
                        // descendants are re-parented and no longer findable.
                        $descendants = self::descendants($pid);
                        $this->terminate($process, $pid, $descendants, 15);
                        $graceDeadline = microtime(true) + $this->terminationGrace;
                        do {
                            delay(0.001);
                            $status = proc_get_status($process);
                            $this->drain($pipes[1], $stdout, $stdoutTruncated);
                            $this->drain($pipes[2], $stderr, $stderrTruncated);
                        } while ($status['running'] && microtime(true) < $graceDeadline);
                        if ($status['running']) {
                            // Also what was forked during the grace period.
                            $descendants += self::descendants($pid);
                        }
                        $this->terminate($status['running'] ? $process : null, $pid, $descendants, 9);
                        break;
                    }
                    delay(0.001);
                }
            } finally {
                if (is_resource($pipes[0])) {
                    fclose($pipes[0]);
                }
                $this->drain($pipes[1], $stdout, $stdoutTruncated);
                $this->drain($pipes[2], $stderr, $stderrTruncated);
                fclose($pipes[1]);
                fclose($pipes[2]);
            }

            $exitCode = proc_close($process);
            if ($exitCode === -1 && $knownExitCode >= 0) {
                $exitCode = $knownExitCode;
            }
            return new ProcessResult(
                $kind,
                $exitCode,
                $stdout,
                $stderr,
                microtime(true) - $started,
                $stdoutTruncated,
                $stderrTruncated,
            );
        }

        /** @param resource $stream */
        private function drain($stream, string &$output, bool &$truncated): void
        {
            for ($read = 0; $read < 64; ++$read) {
                [$chunk] = streamCall(static fn () => fread($stream, 8192));
                if (!is_string($chunk) || $chunk === '') {
                    return;
                }
                $remaining = $this->maxOutputBytes - strlen($output);
                if ($remaining > 0) {
                    $output .= substr($chunk, 0, $remaining);
                }
                if (strlen($chunk) > $remaining) {
                    $truncated = true;
                }
            }
        }

        /**
         * Signals the child (null once it was reaped: its pid may be reused)
         * and the descendants of the snapshot that are still the same
         * processes.
         *
         * @param resource|null $process
         * @param array<int, string|null> $descendants pid => start time
         */
        private function terminate($process, int $pid, array $descendants, int $signal): void
        {
            if ($process !== null) {
                if ($pid > 0 && function_exists('posix_kill')) {
                    @posix_kill($pid, $signal);
                } else {
                    @proc_terminate($process, $signal);
                }
            }
            if (!function_exists('posix_kill')) {
                return;
            }
            $current = null;
            foreach ($descendants as $descendant => $startTime) {
                if ($startTime === null) {
                    // ps(1) gives no start time: only signal pids still listed.
                    $current ??= self::processTable();
                    if (!isset($current[$descendant])) {
                        continue;
                    }
                } elseif ((self::linuxStat($descendant)[1] ?? null) !== $startTime) {
                    continue;
                }
                @posix_kill($descendant, $signal);
            }
        }

        /**
         * Every live descendant of $root, found by walking parent links.
         *
         * @return array<int, string|null> pid => start time (null without /proc)
         */
        private static function descendants(int $root): array
        {
            if ($root <= 0) {
                return [];
            }
            $table = self::processTable();
            $children = [];
            foreach ($table as $pid => [$parent]) {
                $children[$parent][] = $pid;
            }
            $found = [];
            $queue = [$root];
            while ($queue !== []) {
                foreach ($children[array_pop($queue)] ?? [] as $child) {
                    if (!isset($found[$child])) {
                        $found[$child] = $table[$child][1];
                        $queue[] = $child;
                    }
                }
            }
            return $found;
        }

        /** @return array<int, array{0: int, 1: string|null}> pid => [parent pid, start time] */
        private static function processTable(): array
        {
            $table = [];
            $entries = is_dir('/proc/self/task') ? @scandir('/proc') : false;
            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    if (ctype_digit($entry) && ($stat = self::linuxStat((int) $entry)) !== null) {
                        $table[(int) $entry] = $stat;
                    }
                }
                return $table;
            }
            $pipes = [];
            $ps = @proc_open(
                ['ps', '-A', '-o', 'pid=', '-o', 'ppid='],
                [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
            );
            if (!is_resource($ps)) {
                return [];
            }
            $listing = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($ps);
            foreach (explode("\n", is_string($listing) ? $listing : '') as $line) {
                $fields = preg_split('/\s+/', trim($line));
                if (is_array($fields) && count($fields) === 2 && ctype_digit($fields[0]) && ctype_digit($fields[1])) {
                    $table[(int) $fields[0]] = [(int) $fields[1], null];
                }
            }
            return $table;
        }

        /**
         * Parent pid and start time from /proc/<pid>/stat; null for a missing
         * or zombie process. The command name may hold spaces and ')'.
         *
         * @return array{0: int, 1: string}|null
         */
        private static function linuxStat(int $pid): ?array
        {
            $stat = @file_get_contents("/proc/{$pid}/stat");
            $close = is_string($stat) ? strrpos($stat, ')') : false;
            if (!is_string($stat) || $close === false) {
                return null;
            }
            // Fields after the name: state, ppid, ... starttime (field 22).
            $fields = explode(' ', substr($stat, $close + 2));
            if (!isset($fields[19]) || $fields[0] === 'Z' || $fields[0] === 'X') {
                return null;
            }
            return [(int) $fields[1], $fields[19]];
        }

        /** @param list<string> $arguments */
        public function php(string $script, array $arguments = [], float $timeout = 30.0): ProcessResult
        {
            $binary = is_file(PHP_BINARY) ? PHP_BINARY : PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';
            return $this->run([$binary, $script, ...$arguments], timeout: $timeout);
        }
    }
}
