<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Ops\Executable;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Proc;

/**
 * pamd: the per-user process-manager daemon (src/process_manager.rs daemon_serve).
 *
 * One process, one loop: it accepts client requests on the Unix socket, runs
 * each command as `pam __manager_local` in the client's directory, supervises
 * online applications (automatic restart with backoff, circuit breaker),
 * probes HTTP health checks without blocking, and samples resource history
 * every minute. It sleeps in stream_select() until the next deadline (at most
 * 250 ms, the Rust supervision interval) or a client, a probe socket or
 * SIGCHLD wakes it.
 */
final class Pamd
{
    private const SUPERVISION_INTERVAL = 0.25;
    private const RESOURCE_SAMPLE_INTERVAL = 60.0;
    private const MAX_CONCURRENT_HEALTH_PROBES = 64;
    private const REQUEST_READ_TIMEOUT = 10;

    /** @var array<string, array> in-flight health probes by application name */
    private array $probes = [];

    public static function serve(): int
    {
        return (new self())->loop();
    }

    private function loop(): int
    {
        $socket = Paths::daemonSocket();
        if (file_exists($socket) || is_link($socket)) {
            $alive = true;
            try {
                Daemon::request(Daemon::PING);
            } catch (\RuntimeException) {
                $alive = false;
            }
            if ($alive) {
                throw new \RuntimeException('pamd is already running');
            }
            if (!@unlink($socket)) {
                throw new \RuntimeException('cannot remove stale socket: ' . Records::osError());
            }
        }
        if (strlen($socket) >= Paths::SUN_PATH_LENGTH) {
            throw new \RuntimeException("cannot bind daemon socket {$socket}: path must be shorter than SUN_LEN");
        }
        $previous = umask(0077);
        $server = @stream_socket_server("unix://{$socket}", $errno, $error);
        umask($previous);
        if ($server === false) {
            throw new \RuntimeException("cannot bind daemon socket {$socket}: {$error} (os error {$errno})");
        }
        if (!@chmod($socket, 0600)) {
            throw new \RuntimeException(Records::osError());
        }
        // Masters are started through a short-lived `pam start` process; as the
        // child subreaper pamd adopts them and learns how each one ended.
        if (function_exists('pam_cli_set_child_subreaper')) {
            pam_cli_set_child_subreaper();
        }
        $paths = Paths::load();
        if (file_exists("{$paths->base}/dump.json")) {
            try {
                Manager::resurrectSaved();
            } catch (\RuntimeException $failure) {
                self::log("pamd could not restore saved applications: {$failure->getMessage()}");
            }
        }
        try {
            ResourceHistory::record($paths);
        } catch (\RuntimeException $failure) {
            self::log("pamd could not record initial resource history: {$failure->getMessage()}");
        }
        // SIGCHLD interrupts stream_select(), so a restarted master that dies is reaped at once.
        pcntl_async_signals(true);
        pcntl_signal(SIGCHLD, static function (): void {
        });
        $nextSample = microtime(true) + self::RESOURCE_SAMPLE_INTERVAL;
        $nextSupervision = microtime(true);
        while (true) {
            $reaped = self::reapChildren();
            try {
                $this->applyProbeResults($paths);
            } catch (\RuntimeException $failure) {
                self::log("pamd health result error: {$failure->getMessage()}");
            }
            if ($reaped || microtime(true) >= $nextSupervision) {
                $earliestRestart = null;
                try {
                    $earliestRestart = Supervisor::supervise($paths);
                } catch (\RuntimeException $failure) {
                    self::log("pamd supervision error: {$failure->getMessage()}");
                }
                try {
                    $this->scheduleProbes($paths);
                } catch (\RuntimeException $failure) {
                    self::log("pamd health scheduling error: {$failure->getMessage()}");
                }
                $nextSupervision = microtime(true) + Supervisor::nextDelay(Manager::epochMillis(), $earliestRestart);
            }
            if (microtime(true) >= $nextSample) {
                try {
                    ResourceHistory::record($paths);
                } catch (\RuntimeException $failure) {
                    self::log("pamd could not record resource history: {$failure->getMessage()}");
                }
                $nextSample = microtime(true) + self::RESOURCE_SAMPLE_INTERVAL;
            }

            $read = [$server];
            $write = [];
            foreach ($this->probes as $probe) {
                if ($probe['written']) {
                    $read[] = $probe['stream'];
                } else {
                    $write[] = $probe['stream'];
                }
            }
            $wait = max(0.0, min($nextSupervision, $this->probeDeadline()) - microtime(true));
            $except = null;
            $ready = @stream_select($read, $write, $except, (int) $wait, (int) (($wait - floor($wait)) * 1000000));
            if ($ready === false || $ready === 0) {
                continue;
            }
            $this->progressProbes($read, $write);
            if (!in_array($server, $read, true)) {
                continue;
            }
            $client = @stream_socket_accept($server, 0);
            if ($client === false) {
                continue;
            }
            [$response, $stop] = $this->handle($client);
            @fwrite($client, Json::encode($response) . "\n");
            fclose($client);
            if ($stop && $response['ok']) {
                break;
            }
        }
        fclose($server);
        if (!@unlink($socket)) {
            throw new \RuntimeException('cannot remove daemon socket: ' . Records::osError());
        }
        return 0;
    }

    /** @return array{0: array, 1: bool} */
    private function handle($client): array
    {
        try {
            if (function_exists('pam_cli_peer_uid')) {
                $uid = @pam_cli_peer_uid($client);
                if ($uid === false) {
                    throw new \RuntimeException(Records::osError());
                }
                if ($uid !== posix_geteuid()) {
                    throw new \RuntimeException('peer UID does not own this pamd');
                }
            }
            stream_set_timeout($client, self::REQUEST_READ_TIMEOUT);
            $bytes = stream_get_contents($client, Daemon::MAX_MESSAGE_BYTES + 1);
            if ($bytes === false) {
                throw new \RuntimeException('cannot read the daemon request');
            }
            if (strlen($bytes) > Daemon::MAX_MESSAGE_BYTES) {
                throw new \RuntimeException('daemon request exceeds size limit');
            }
            try {
                $request = Json::decode($bytes);
            } catch (\JsonException $error) {
                throw new \RuntimeException("invalid daemon request: {$error->getMessage()}");
            }
            if (!is_array($request) || !is_int($request['schemaVersion'] ?? null) || !is_int($request['operationCode'] ?? null)) {
                throw new \RuntimeException('invalid daemon request: missing field `schemaVersion`');
            }
            if ($request['schemaVersion'] !== 1) {
                throw new \RuntimeException('unsupported daemon schema');
            }
            $operation = $request['operationCode'];
            if ($operation === Daemon::PING || $operation === Daemon::STOP) {
                return [self::response(true, 'ok'), $operation === Daemon::STOP];
            }
            if ($operation !== Daemon::EXECUTE) {
                throw new \RuntimeException('unsupported daemon operation');
            }
            $command = $request['command'] ?? null;
            if (!is_string($command)) {
                throw new \RuntimeException('execute requires command');
            }
            $arguments = $request['arguments'] ?? [];
            if (!is_array($arguments) || !Commands::daemonManaged($command) || count($arguments) > 256
                || array_filter($arguments, 'is_string') !== $arguments) {
                throw new \RuntimeException('command is not allowed through pamd');
            }
            $cwd = $request['workingDirectory'] ?? null;
            if (!is_string($cwd)) {
                throw new \RuntimeException('execute requires cwd');
            }
            $resolved = @realpath($cwd);
            if ($resolved === false) {
                throw new \RuntimeException('cannot resolve client cwd: No such file or directory (os error 2)');
            }
            if (!is_dir($resolved)) {
                throw new \RuntimeException('client cwd is not a directory');
            }
            [$code, $stdout, $stderr] = self::runManagerLocal($command, array_values($arguments), $resolved);
            if (!mb_check_encoding($stdout, 'UTF-8')) {
                throw new \RuntimeException('manager stdout is not UTF-8');
            }
            if (!mb_check_encoding($stderr, 'UTF-8')) {
                throw new \RuntimeException('manager stderr is not UTF-8');
            }
            if (strlen($stdout) + strlen($stderr) > Daemon::MAX_RESPONSE_BYTES) {
                throw new \RuntimeException('manager response exceeds 2 MiB');
            }
            return [self::response(true, 'ok', $code, $stdout, $stderr), false];
        } catch (\RuntimeException $failure) {
            return [self::response(false, $failure->getMessage(), 1), false];
        }
    }

    private static function response(bool $ok, string $message, int $exitCode = 0, string $stdout = '', string $stderr = ''): array
    {
        return [
            'schemaVersion' => 1,
            'ok' => $ok,
            'pid' => getmypid(),
            'message' => $message,
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    /**
     * `pam __manager_local <command> <args>` in $cwd, output captured through
     * socket pairs (bounded to 2 MiB + 1 so oversized output is detected).
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private static function runManagerLocal(string $command, array $arguments, string $cwd): array
    {
        $out = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $err = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($out === false || $err === false) {
            throw new \RuntimeException('cannot execute manager command: cannot create output pipes');
        }
        try {
            $pid = Proc::spawn([...Executable::self(), '__manager_local', $command, ...$arguments], null, $cwd, [0 => '/dev/null', 1 => $out[1], 2 => $err[1]]);
        } catch (\RuntimeException $error) {
            fclose($out[0]);
            fclose($err[0]);
            throw new \RuntimeException("cannot execute manager command: {$error->getMessage()}");
        } finally {
            fclose($out[1]);
            fclose($err[1]);
        }
        $buffers = [0 => '', 1 => ''];
        $open = [0 => $out[0], 1 => $err[0]];
        $limit = Daemon::MAX_RESPONSE_BYTES + 1;
        while ($open !== []) {
            $read = array_values($open);
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) === false) {
                continue;
            }
            foreach ($open as $index => $stream) {
                if (!in_array($stream, $read, true)) {
                    continue;
                }
                $chunk = fread($stream, 65536);
                if ($chunk === '' || $chunk === false) {
                    fclose($stream);
                    unset($open[$index]);
                    continue;
                }
                if (strlen($buffers[0]) + strlen($buffers[1]) < $limit) {
                    $buffers[$index] .= $chunk;
                }
            }
        }
        $status = Proc::waitStatus($pid, true);
        $code = $status !== null && pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 1;
        return [$code, $buffers[0], $buffers[1]];
    }

    // ---- children ----------------------------------------------------------------

    /** reap_daemon_children(): reaps every exited child and logs unexpected master exits. */
    public static function reapChildren(): bool
    {
        $reaped = false;
        while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            $reaped = true;
            Proc::forget($pid);
            self::logUnexpectedExit($pid, $status);
        }
        return $reaped;
    }

    private static function logUnexpectedExit(int $pid, int $status): void
    {
        $owner = null;
        try {
            foreach (Records::all(Paths::load()) as $record) {
                $state = Records::runningState($record);
                if ($state !== null && $state['pid'] === $pid) {
                    $owner = $record['name'];
                    break;
                }
            }
        } catch (\RuntimeException) {
        }
        $clean = pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
        if ($owner !== null) {
            self::log("pamd: master {$pid} of \"{$owner}\" " . self::describeWaitStatus($status));
        } elseif (!$clean) {
            self::log("pamd: process {$pid} " . self::describeWaitStatus($status));
        }
    }

    /** describe_wait_status(). */
    public static function describeWaitStatus(int $status): string
    {
        if (pcntl_wifsignaled($status)) {
            $signal = pcntl_wtermsig($status);
            $name = [
                1 => 'Hangup', 2 => 'Interrupt', 3 => 'Quit', 4 => 'Illegal instruction', 5 => 'Trace/breakpoint trap',
                6 => 'Aborted', 7 => 'Bus error', 8 => 'Floating point exception', 9 => 'Killed', 10 => 'User defined signal 1',
                11 => 'Segmentation fault', 12 => 'User defined signal 2', 13 => 'Broken pipe', 14 => 'Alarm clock', 15 => 'Terminated',
            ][$signal] ?? "Unknown signal {$signal}";
            $core = ($status & 0x80) !== 0 ? ', core dumped' : '';
            return "killed by signal {$signal} ({$name}{$core})";
        }
        if (pcntl_wifexited($status)) {
            return 'exited with status ' . pcntl_wexitstatus($status);
        }
        return sprintf('ended with wait status %#x', $status);
    }

    // ---- health probes --------------------------------------------------------------

    /** schedule_health_probes(): starts due probes (non-blocking connects). */
    private function scheduleProbes(Paths $paths): void
    {
        $now = Manager::epochMillis();
        foreach (Records::all($paths) as $record) {
            if (count($this->probes) >= self::MAX_CONCURRENT_HEALTH_PROBES) {
                break;
            }
            if ($record['healthCheckAddress'] === null || $record['healthCheckPath'] === null) {
                continue;
            }
            $state = Records::runningState($record);
            if ($state === null || !MasterState::isRunning($state)) {
                continue;
            }
            if ($record['desiredStateCode'] !== Records::STATE_ONLINE
                || isset($this->probes[$record['name']])
                || max(0, $now - $state['startedAtMillis']) < $record['healthCheckStartPeriodMillis']
                || ($record['lastHealthCheckAtMillis'] !== null && max(0, $now - $record['lastHealthCheckAtMillis']) < $record['healthCheckIntervalMillis'])) {
                continue;
            }
            $timeout = $record['healthCheckTimeoutMillis'] / 1000;
            $probe = [
                'name' => $record['name'],
                'pid' => $state['pid'],
                'address' => $record['healthCheckAddress'],
                'path' => $record['healthCheckPath'],
                'timeout' => $timeout,
                'deadline' => microtime(true) + $timeout,
                'written' => false,
                'buffer' => '',
                'done' => false,
                'success' => false,
            ];
            $stream = @stream_socket_client("tcp://{$record['healthCheckAddress']}", $errno, $error, $timeout, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
            if ($stream === false) {
                $probe['done'] = true;
            } else {
                stream_set_blocking($stream, false);
                $probe['stream'] = $stream;
            }
            $this->probes[$record['name']] = $probe;
        }
    }

    private function probeDeadline(): float
    {
        $deadline = INF;
        foreach ($this->probes as $probe) {
            $deadline = min($deadline, $probe['done'] ? 0.0 : $probe['deadline']);
        }
        return $deadline;
    }

    private function progressProbes(array $read, array $write): void
    {
        foreach ($this->probes as $name => &$probe) {
            if ($probe['done']) {
                continue;
            }
            $stream = $probe['stream'];
            if (!$probe['written'] && in_array($stream, $write, true)) {
                $request = "GET {$probe['path']} HTTP/1.1\r\nHost: {$probe['address']}\r\nConnection: close\r\n\r\n";
                if (@fwrite($stream, $request) !== strlen($request)) {
                    $probe['done'] = true;
                    continue;
                }
                $probe['written'] = true;
                $probe['deadline'] = microtime(true) + $probe['timeout'];
            } elseif ($probe['written'] && in_array($stream, $read, true)) {
                $chunk = @fread($stream, 8193 - strlen($probe['buffer']));
                if ($chunk === '' || $chunk === false) {
                    if (feof($stream) || $chunk === false) {
                        $probe['done'] = true;
                        $probe['success'] = self::successfulStatusLine($probe['buffer']);
                    }
                    continue;
                }
                $probe['buffer'] .= $chunk;
                if (strlen($probe['buffer']) > 8192) {
                    $probe['done'] = true;
                }
            }
        }
        unset($probe);
    }

    private static function successfulStatusLine(string $bytes): bool
    {
        if (strlen($bytes) > 8192) {
            return false;
        }
        $line = explode("\n", $bytes, 2)[0];
        if (!mb_check_encoding($line, 'UTF-8')) {
            return false;
        }
        if (str_ends_with($line, "\r")) {
            $line = substr($line, 0, -1);
        }
        $fields = preg_split('/\s+/', trim($line));
        if (!in_array($fields[0] ?? '', ['HTTP/1.0', 'HTTP/1.1'], true)) {
            return false;
        }
        $code = Validate::parseUnsigned($fields[1] ?? '');
        return $code !== null && $code >= 200 && $code < 300;
    }

    /** apply_health_probe_results() for finished or timed-out probes. */
    private function applyProbeResults(Paths $paths): void
    {
        $now = microtime(true);
        foreach ($this->probes as $name => $probe) {
            if (!$probe['done'] && $probe['deadline'] > $now) {
                continue;
            }
            unset($this->probes[$name]);
            if (isset($probe['stream'])) {
                fclose($probe['stream']);
            }
            $success = $probe['done'] && $probe['success'];
            $checkedAt = Manager::epochMillis();
            $path = $paths->application($name);
            try {
                $record = Records::read($path);
            } catch (\RuntimeException) {
                continue;
            }
            $state = Records::runningState($record);
            if ($record['desiredStateCode'] !== Records::STATE_ONLINE
                || $record['healthCheckAddress'] !== $probe['address']
                || $record['healthCheckPath'] !== $probe['path']
                || ($state['pid'] ?? null) !== $probe['pid']) {
                continue;
            }
            $record['lastHealthCheckAtMillis'] = $checkedAt;
            if ($success) {
                $record['consecutiveHealthFailures'] = 0;
                $record['lastHealthSuccessAtMillis'] = $checkedAt;
                $record['healthStateCode'] = Records::HEALTH_HEALTHY;
            } else {
                $record['consecutiveHealthFailures'] = min($record['consecutiveHealthFailures'] + 1, 4294967295);
                if ($record['consecutiveHealthFailures'] >= $record['healthCheckFailureThreshold']) {
                    $record['healthStateCode'] = Records::HEALTH_UNHEALTHY;
                    $record['totalUnhealthyRestartCount']++;
                    Records::write($path, $record);
                    if ($state !== null && MasterState::isRunning($state)) {
                        MasterState::signal($state, SIGKILL);
                    }
                    continue;
                }
                $record['healthStateCode'] = Records::HEALTH_FAILING;
            }
            Records::write($path, $record);
        }
    }

    private static function log(string $line): void
    {
        fwrite(STDERR, $line . "\n");
    }
}
