<?php

declare(strict_types=1);

namespace Pam\Task {
    use Pam\Async\Future;
    use Pam\Async\NativeOperation;
    use Pam\Async\OperationKind;
    use function Pam\Async\delay;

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
     * Runs commands in child processes, each in its own process group so a
     * timeout kills the whole tree (and whatever the command leaves behind
     * when it exits).
     *
     * On the request Fiber the child is spawned by the runtime's native
     * process operation (the one behind Pam\Process\Command), which sets the
     * group before exec. Elsewhere (futures, CLI scripts) the child is started
     * through setsid(1); without setsid the group is best effort.
     */
    final class ProcessPool
    {
        /** Limits of the native process operation (c/src/ops_process.c). */
        private const NATIVE_MAX_BYTES = 64 * 1024 * 1024;
        private const NATIVE_MAX_ARGUMENTS = 4096;
        private const NATIVE_MAX_GRACE_MS = 600_000;

        private static string|false|null $setsid = null;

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
                    'terminationGraceMs' => (int) ceil($this->terminationGrace * 1000),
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

        /**
         * setsid(1) from PATH, resolved once per process. It makes the child a
         * session and group leader before exec, so the pid is the group id.
         */
        private static function setsid(): ?string
        {
            if (self::$setsid === null) {
                self::$setsid = self::findExecutable('setsid') ?? false;
            }
            return self::$setsid === false ? null : self::$setsid;
        }

        private static function findExecutable(string $program): ?string
        {
            if ($program === '') {
                return null;
            }
            if (str_contains($program, '/')) {
                return is_file($program) && is_executable($program) ? $program : null;
            }
            $path = getenv('PATH');
            foreach (explode(PATH_SEPARATOR, is_string($path) && $path !== '' ? $path : '/bin:/usr/bin') as $directory) {
                $candidate = ($directory === '' ? '.' : rtrim($directory, '/')) . '/' . $program;
                if (is_file($candidate) && is_executable($candidate)) {
                    return $candidate;
                }
            }
            return null;
        }

        /** @param list<string> $command */
        private function execute(array $command, string $stdin, float $started, float $deadline): ProcessResult
        {
            $setsid = self::setsid();
            if ($setsid !== null) {
                // setsid would report a missing program as exit 127; keep
                // proc_open's behavior of failing before anything runs.
                if (self::findExecutable($command[0]) === null) {
                    throw new \RuntimeException('Unable to start isolated process.');
                }
                $command = [$setsid, '--', ...$command];
            }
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
            $pid = null;

            $initialStatus = proc_get_status($process);
            $pid = $initialStatus['pid'];
            if ($setsid === null && $pid > 0 && function_exists('posix_setpgid')) {
                // Best effort: fails with EACCES once the child has exec'd.
                @posix_setpgid($pid, $pid);
            }

            try {
                while (true) {
                    $status = proc_get_status($process);
                    $this->drain($pipes[1], $stdout, $stdoutTruncated);
                    $this->drain($pipes[2], $stderr, $stderrTruncated);

                    if (is_resource($pipes[0])) {
                        if ($stdinOffset >= strlen($stdin)) {
                            fclose($pipes[0]);
                        } else {
                            $written = @fwrite($pipes[0], substr($stdin, $stdinOffset, 16 * 1024));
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
                        $this->terminate($process, $pid, 15);
                        $graceDeadline = microtime(true) + $this->terminationGrace;
                        do {
                            delay(0.001);
                            $status = proc_get_status($process);
                            $this->drain($pipes[1], $stdout, $stdoutTruncated);
                            $this->drain($pipes[2], $stderr, $stderrTruncated);
                        } while ($status['running'] && microtime(true) < $graceDeadline);
                        if ($status['running']) {
                            $this->terminate($process, $pid, 9);
                        }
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

            if ($setsid !== null && $pid > 0 && function_exists('posix_kill')) {
                // Like the native operation: descendants left in the group
                // must not outlive the command (the group id stays reserved
                // while any member is alive, so this cannot hit another group).
                @posix_kill(-$pid, 9);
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
                $chunk = @fread($stream, 8192);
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

        /** @param resource $process */
        private function terminate($process, ?int $pid, int $signal): void
        {
            if ($pid !== null && $pid > 0 && function_exists('posix_kill')) {
                if (@posix_kill(-$pid, $signal)) {
                    return;
                }
                @posix_kill($pid, $signal);
            }
            @proc_terminate($process, $signal);
        }

        /** @param list<string> $arguments */
        public function php(string $script, array $arguments = [], float $timeout = 30.0): ProcessResult
        {
            $binary = is_file(PHP_BINARY) ? PHP_BINARY : PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';
            return $this->run([$binary, $script, ...$arguments], timeout: $timeout);
        }
    }
}
