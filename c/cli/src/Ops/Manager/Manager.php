<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Io;
use Pam\Cli\Ops\Errors;
use Pam\Cli\Ops\Executable;
use Pam\Cli\Ops\Fs;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Proc;
use Pam\Cli\Ops\Term;

/**
 * Imperative process-manager commands of src/process_manager.rs:
 * up, ps, status/describe, reload, stop, restart, scale, delete, logs, save,
 * resurrect, startup, daemon. Errors are \RuntimeException with the Rust
 * message; the command classes turn them into PAM-E005.
 */
final class Manager
{
    public const MAX_ENVIRONMENT_FILE_BYTES = 65536;
    public const MAX_ENVIRONMENT_VARIABLES = 256;
    private const READINESS_POLL_MICROS = 10000;

    // ---- up ---------------------------------------------------------------

    /** @param list<string> $arguments */
    public static function up(array $arguments, Io $io): int
    {
        $name = $target = $workers = $maxRequests = $taskWorkers = $environmentFile = $healthCheckUrl = null;
        $memoryWarning = $taskWarning = $memoryMax = $taskMax = null;
        $attach = $json = false;
        $logMaxBytes = Records::DEFAULT_LOG_MAX_BYTES;
        $logRetain = Records::DEFAULT_LOG_RETAIN;
        $phpExtensions = [];
        $isolation = false;
        $shutdownTimeout = Records::DEFAULT_SHUTDOWN_TIMEOUT_MILLIS;
        $healthInterval = Records::DEFAULT_HEALTH_INTERVAL_MILLIS;
        $healthTimeout = Records::DEFAULT_HEALTH_TIMEOUT_MILLIS;
        $healthStartPeriod = 0;
        $healthFailures = Records::DEFAULT_HEALTH_FAILURE_THRESHOLD;
        $autoRestart = true;
        $restartDelay = Records::DEFAULT_RESTART_DELAY_MILLIS;
        $restartBackoffMax = Records::DEFAULT_RESTART_BACKOFF_MAX_MILLIS;
        $maxUnstable = Records::DEFAULT_MAX_UNSTABLE_RESTARTS;
        $minUptime = Records::DEFAULT_MIN_UPTIME_MILLIS;
        $applicationArguments = [];
        $count = count($arguments);
        for ($i = 0; $i < $count; $i++) {
            $argument = $arguments[$i];
            $next = static function () use ($arguments, &$i): ?string {
                return $arguments[++$i] ?? null;
            };
            switch ($argument) {
                case '--name': $name = Validate::requiredUtf8($next(), '--name'); break;
                case '--workers': $workers = Validate::requiredPositive($next(), '--workers'); break;
                case '--max-requests': $maxRequests = Validate::requiredPositive($next(), '--max-requests'); break;
                case '--task-workers':
                    $value = Validate::requiredUtf8($next(), '--task-workers');
                    $parsed = Validate::parseUnsigned($value);
                    if ($value !== 'auto' && ($parsed === null || $parsed > 65535)) {
                        throw new \RuntimeException('--task-workers requires a number or auto');
                    }
                    $taskWorkers = $value;
                    break;
                case '--attach': $attach = true; break;
                case '--json': $json = true; break;
                case '--no-autorestart': $autoRestart = false; break;
                case '--env-file': $environmentFile = Validate::requiredUtf8($next(), '--env-file'); break;
                case '--php-extension':
                    $isolation = true;
                    $phpExtensions[] = Validate::requiredUtf8($next(), '--php-extension');
                    break;
                case '--isolate-php-extensions': $isolation = true; break;
                case '--shutdown-timeout-ms': $shutdownTimeout = Validate::requiredPositive($next(), '--shutdown-timeout-ms'); break;
                case '--health-check-url': $healthCheckUrl = Validate::requiredUtf8($next(), '--health-check-url'); break;
                case '--health-check-interval-ms': $healthInterval = Validate::requiredPositive($next(), '--health-check-interval-ms'); break;
                case '--health-check-timeout-ms': $healthTimeout = Validate::requiredPositive($next(), '--health-check-timeout-ms'); break;
                case '--health-check-start-period-ms': $healthStartPeriod = Validate::requiredU64($next(), '--health-check-start-period-ms'); break;
                case '--health-check-failures':
                    $healthFailures = Validate::requiredPositive($next(), '--health-check-failures');
                    if ($healthFailures > 4294967295) {
                        throw new \RuntimeException('--health-check-failures is too large');
                    }
                    break;
                case '--restart-delay-ms': $restartDelay = Validate::requiredPositive($next(), '--restart-delay-ms'); break;
                case '--restart-backoff-max-ms': $restartBackoffMax = Validate::requiredPositive($next(), '--restart-backoff-max-ms'); break;
                case '--max-unstable-restarts':
                    $maxUnstable = Validate::requiredPositive($next(), '--max-unstable-restarts');
                    if ($maxUnstable > 4294967295) {
                        throw new \RuntimeException('--max-unstable-restarts is too large');
                    }
                    break;
                case '--min-uptime-ms': $minUptime = Validate::requiredPositive($next(), '--min-uptime-ms'); break;
                case '--log-max-bytes': $logMaxBytes = Validate::requiredPositive($next(), '--log-max-bytes'); break;
                case '--log-retain':
                    $logRetain = Validate::requiredPositive($next(), '--log-retain');
                    if ($logRetain > Records::MAX_LOG_RETAIN) {
                        throw new \RuntimeException('--log-retain cannot exceed ' . Records::MAX_LOG_RETAIN);
                    }
                    break;
                case '--memory-warning-bytes': $memoryWarning = Validate::requiredPositive($next(), '--memory-warning-bytes'); break;
                case '--task-warning-count': $taskWarning = Validate::requiredPositive($next(), '--task-warning-count'); break;
                case '--memory-max-bytes': $memoryMax = Validate::requiredPositive($next(), '--memory-max-bytes'); break;
                case '--task-max-count': $taskMax = Validate::requiredPositive($next(), '--task-max-count'); break;
                case '--':
                    $applicationArguments = array_slice($arguments, $i + 1);
                    $i = $count;
                    break;
                default:
                    if (str_starts_with($argument, '-')) {
                        throw new \RuntimeException("unknown up option: {$argument}");
                    }
                    if ($target !== null) {
                        throw new \RuntimeException('pam up accepts at most one application target before `--`');
                    }
                    $target = $argument;
            }
        }
        Validate::resourcePolicy($memoryWarning, $taskWarning, $memoryMax, $taskMax, 'application');
        if (count($phpExtensions) > 64) {
            throw new \RuntimeException('--php-extension cannot select more than 64 extensions');
        }
        foreach ($phpExtensions as $extension) {
            self::validatePhpExtension($extension);
        }
        $phpExtensions = self::normalizedPhpExtensions($phpExtensions);
        Validate::shutdownPolicy($shutdownTimeout);
        Validate::recoveryPolicy($restartDelay, $restartBackoffMax, $maxUnstable, $minUptime);
        $healthCheck = Validate::healthPolicy($healthCheckUrl, $healthInterval, $healthTimeout, $healthFailures);
        Validate::healthStartPeriod($healthStartPeriod, $healthCheck !== null);
        if ($healthCheck !== null && !$autoRestart) {
            throw new \RuntimeException('health checks require automatic restart');
        }

        $cwd = getcwd() === false ? false : realpath(getcwd());
        if ($cwd === false) {
            throw new \RuntimeException('cannot resolve application directory: No such file or directory (os error 2)');
        }
        if ($environmentFile !== null) {
            $environmentFile = self::resolveEnvironmentFile($cwd, $environmentFile);
        }
        $laravel = is_file("{$cwd}/artisan") && $target === null;
        $target ??= $laravel ? 'artisan' : 'index.php';
        $inferred = basename($cwd);
        $name ??= $inferred === '' || !mb_check_encoding($inferred, 'UTF-8') ? 'pam-app' : $inferred;
        Validate::name($name);
        $paths = Paths::load();
        $recordPath = $paths->application($name);
        if (file_exists($recordPath)) {
            $record = Records::read($recordPath);
            if (Records::isOnline($record)) {
                throw new \RuntimeException("application \"{$name}\" is already online");
            }
            throw new \RuntimeException("application \"{$name}\" already exists; delete or restart it");
        }

        $masterStateFile = "{$paths->runtime}/{$name}.master.json";
        $stdoutLog = "{$paths->logs}/{$name}.out.log";
        $stderrLog = "{$paths->logs}/{$name}.error.log";
        self::rotateLog($stdoutLog, $logMaxBytes, $logRetain);
        self::rotateLog($stderrLog, $logMaxBytes, $logRetain);
        $launch = $laravel ? ['octane:start'] : ['start', $target, '--state-file', $masterStateFile];
        if ($workers !== null) {
            array_push($launch, '--workers', (string) $workers);
        }
        if ($maxRequests !== null) {
            array_push($launch, '--max-requests', (string) $maxRequests);
        }
        if ($taskWorkers !== null) {
            array_push($launch, '--task-workers', $taskWorkers);
        }
        if ($isolation) {
            $launch[] = '--isolate-php-extensions';
        }
        foreach ($phpExtensions as $extension) {
            array_push($launch, '--php-extension', $extension);
        }
        if ($applicationArguments !== []) {
            $launch[] = '--';
            array_push($launch, ...$applicationArguments);
        }
        $stdio = $attach ? [] : [0 => '/dev/null', 1 => Fs::secureAppendPath($stdoutLog), 2 => Fs::secureAppendPath($stderrLog)];
        try {
            $pid = self::spawnManaged($launch, $cwd, $name, $memoryMax, $taskMax, $environmentFile, $stdio, !$attach);
        } catch (\RuntimeException $error) {
            throw new \RuntimeException("cannot start \"{$name}\": {$error->getMessage()}");
        }
        $effectiveState = $laravel ? "{$cwd}/.pam/octane.json" : $masterStateFile;
        $deadline = microtime(true) + 30.0;
        while (true) {
            $state = MasterState::tryRead($effectiveState);
            if ($state !== null && MasterState::isRunning($state)) {
                break;
            }
            $code = Proc::wait($pid);
            if ($code !== null) {
                throw Errors::exitedBeforeReadiness("application \"{$name}\" exited before readiness with " . Proc::describeStatus($code) . "; inspect {$stderrLog}", $stderrLog);
            }
            if (microtime(true) >= $deadline) {
                throw new \RuntimeException("application \"{$name}\" did not become ready; inspect {$stderrLog}");
            }
            usleep(50000);
        }
        $record = Records::normalize([
            'schemaVersion' => 2,
            'name' => $name,
            'kindCode' => $laravel ? Records::KIND_LARAVEL_OCTANE : Records::KIND_RUNTIME,
            'workingDirectory' => $cwd,
            'command' => [Executable::path(), ...$launch],
            'declarativeIdentitySha256' => null,
            'phpExtensions' => $phpExtensions,
            'phpExtensionIsolation' => $isolation,
            'masterStateFile' => $effectiveState,
            'stdoutLog' => $stdoutLog,
            'stderrLog' => $stderrLog,
            'logMaxBytes' => $logMaxBytes,
            'logRetain' => $logRetain,
            'memoryWarningBytes' => $memoryWarning,
            'taskWarningCount' => $taskWarning,
            'memoryMaxBytes' => $memoryMax,
            'taskMaxCount' => $taskMax,
            'environmentFile' => $environmentFile,
            'shutdownTimeoutMillis' => $shutdownTimeout,
            'healthCheckAddress' => $healthCheck[0] ?? null,
            'healthCheckPath' => $healthCheck[1] ?? null,
            'healthCheckIntervalMillis' => $healthInterval,
            'healthCheckTimeoutMillis' => $healthTimeout,
            'healthCheckStartPeriodMillis' => $healthStartPeriod,
            'healthCheckFailureThreshold' => $healthFailures,
            'healthStateCode' => Records::initialHealthState($healthCheckUrl !== null, $healthStartPeriod),
            'desiredStateCode' => Records::STATE_ONLINE,
            'autoRestart' => $autoRestart,
            'restartDelayMillis' => $restartDelay,
            'restartBackoffMaxMillis' => $restartBackoffMax,
            'maxUnstableRestarts' => $maxUnstable,
            'minUptimeMillis' => $minUptime,
            'recoveryStateCode' => $autoRestart ? Records::RECOVERY_HEALTHY : Records::RECOVERY_DISABLED,
            'createdAtMillis' => self::epochMillis(),
        ]);
        Records::write($recordPath, $record);
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode(Records::applicationJson($record, $state)));
        } else {
            $out->line("Started {$record['name']} (PID {$state['pid']}, {$state['workers']} workers)");
        }
        if ($attach) {
            $code = Proc::wait($pid, true) ?? 1;
            return $code > 128 ? 1 : $code;
        }
        return 0;
    }

    /**
     * managed_launch_command() + spawn: `pam <arguments>` in $cwd, under
     * `systemd-run --user --scope` when cgroup limits are requested.
     */
    public static function spawnManaged(array $arguments, string $cwd, string $name, ?int $memoryMax, ?int $taskMax, ?string $environmentFile, array $stdio, bool $newSession): int
    {
        $argv = [...Executable::runtime(), ...$arguments];
        if ($memoryMax !== null || $taskMax !== null) {
            if (!is_file('/usr/bin/systemd-run')) {
                throw new \RuntimeException('cgroup limits require /usr/bin/systemd-run');
            }
            $prefix = ['/usr/bin/systemd-run', '--user', '--scope', '--quiet', '--collect', "--unit=pam-{$name}-" . getmypid() . '-' . self::epochMillis()];
            if ($memoryMax !== null) {
                array_push($prefix, '--property', "MemoryMax={$memoryMax}");
            }
            if ($taskMax !== null) {
                array_push($prefix, '--property', "TasksMax={$taskMax}");
            }
            $argv = [...$prefix, '--', ...$argv];
        }
        $environment = null;
        if ($environmentFile !== null) {
            $environment = getenv();
            foreach (self::loadEnvironmentFile($environmentFile) as $key => $value) {
                $environment[$key] = $value;
            }
        }
        return Proc::spawn($argv, $environment, $cwd, $stdio, $newSession);
    }

    public static function validatePhpExtension(string $value): void
    {
        if ($value === '' || strlen($value) > 64 || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            throw new \RuntimeException("--php-extension requires a 1-64 character module name containing only letters, digits, '_' or '-'");
        }
    }

    /** normalized_php_extensions(): sorted, unique (BTreeSet). */
    public static function normalizedPhpExtensions(array $extensions): array
    {
        $extensions = array_values(array_unique($extensions));
        sort($extensions, SORT_STRING);
        return $extensions;
    }

    // ---- environment files -------------------------------------------------

    public static function resolveEnvironmentFile(string $root, string $path): string
    {
        $unresolved = str_starts_with($path, '/') ? $path : rtrim($root, '/') . "/{$path}";
        if (is_link($unresolved)) {
            throw new \RuntimeException("refusing symlink environment file {$unresolved}");
        }
        $resolved = realpath($unresolved);
        if ($resolved === false) {
            throw new \RuntimeException("cannot resolve environment file {$path}: No such file or directory (os error 2)");
        }
        self::loadEnvironmentFile($resolved);
        return $resolved;
    }

    /** load_environment_file(): KEY=VALUE lines of a private file. @return array<string, string> */
    public static function loadEnvironmentFile(string $path): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            throw new \RuntimeException("cannot inspect environment file {$path}: " . Records::osError());
        }
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > self::MAX_ENVIRONMENT_FILE_BYTES) {
            throw new \RuntimeException('environment file must be a regular file no larger than ' . self::MAX_ENVIRONMENT_FILE_BYTES . ' bytes');
        }
        if ($stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0077) !== 0) {
            throw new \RuntimeException('environment file must be owned by the current user and mode 0600 or stricter');
        }
        $contents = @file_get_contents($path);
        if ($contents === false || !mb_check_encoding($contents, 'UTF-8')) {
            throw new \RuntimeException("cannot read environment file {$path}: stream did not contain valid UTF-8");
        }
        $environment = [];
        foreach (self::rustLines($contents) as $index => $line) {
            $number = $index + 1;
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = substr($line, 7);
            }
            $equals = strpos($line, '=');
            if ($equals === false) {
                throw new \RuntimeException("environment file line {$number} requires KEY=VALUE");
            }
            $key = trim(substr($line, 0, $equals));
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                throw new \RuntimeException("environment file line {$number} has an invalid key");
            }
            if ($key === 'PAM_MANAGER_STATE_DIR' || $key === 'PAM_MANAGER_RUNTIME_DIR') {
                throw new \RuntimeException("environment file line {$number} overrides reserved manager state");
            }
            $value = trim(substr($line, $equals + 1));
            $first = $value[0] ?? '';
            $last = $value === '' ? '' : $value[strlen($value) - 1];
            if (strlen($value) >= 2 && ($first === "'" || $first === '"') && $first === $last) {
                $value = substr($value, 1, -1);
            } elseif ($first === "'" || $first === '"' || $last === "'" || $last === '"') {
                throw new \RuntimeException("environment file line {$number} has unmatched quotes");
            }
            if (strpbrk($value, "\0\n\r") !== false) {
                throw new \RuntimeException("environment file line {$number} has control characters");
            }
            $environment[$key] = $value;
            if (count($environment) > self::MAX_ENVIRONMENT_VARIABLES) {
                throw new \RuntimeException('environment file cannot exceed ' . self::MAX_ENVIRONMENT_VARIABLES . ' variables');
            }
        }
        ksort($environment, SORT_STRING);
        return $environment;
    }

    /** Rust str::lines(): split on \n, strip one trailing \r, no final empty line. @return list<string> */
    public static function rustLines(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $lines = explode("\n", $text);
        if (end($lines) === '') {
            array_pop($lines);
        }
        return array_map(static fn (string $line): string => str_ends_with($line, "\r") ? substr($line, 0, -1) : $line, $lines);
    }

    // ---- ps / status / describe / reload --------------------------------------

    public static function parseJsonOnly(array $arguments, string $command): bool
    {
        if ($arguments === []) {
            return false;
        }
        if ($arguments === ['--json']) {
            return true;
        }
        throw new \RuntimeException("{$command} accepts only --json");
    }

    /** @return array{0: string, 1: bool} */
    public static function parseNameJson(array $arguments, string $command): array
    {
        $name = null;
        $json = false;
        foreach ($arguments as $argument) {
            if ($argument === '--json') {
                $json = true;
            } elseif (str_starts_with($argument, '-') || $name !== null) {
                throw new \RuntimeException("{$command} requires one application name and optional --json");
            } else {
                $name = $argument;
            }
        }
        if ($name === null) {
            throw new \RuntimeException("{$command} requires an application name");
        }
        Validate::name($name);
        return [$name, $json];
    }

    public static function list(array $arguments, Io $io): int
    {
        $json = self::parseJsonOnly($arguments, 'ps');
        $records = Records::all(Paths::load());
        $out = Term::stdout($io);
        if ($json) {
            $applications = array_map(static fn (array $record): array => Records::applicationJson($record, Records::runningState($record)), $records);
            $out->line(Json::encode(['applications' => $applications, 'schemaVersion' => 1]));
        } elseif ($records === []) {
            $out->line('No managed PAM applications.');
        } else {
            $out->line("NAME\tSTATUS\tPID\tWORKERS\tDIRECTORY");
            foreach ($records as $record) {
                $state = Records::runningState($record);
                $online = $state !== null && MasterState::isRunning($state);
                $out->line(sprintf("%s\t%s\t%d\t%d\t%s", $record['name'], $online ? 'online' : 'stopped', $state['pid'] ?? 0, $state['workers'] ?? 0, $record['workingDirectory']));
            }
        }
        return 0;
    }

    public static function inspect(string $command, array $arguments, Io $io): int
    {
        [$name, $json] = self::parseNameJson($arguments, $command);
        $record = Records::byName($name);
        $state = Records::runningState($record);
        $online = $state !== null && MasterState::isRunning($state);
        $out = Term::stdout($io);
        if ($json || $command === 'describe') {
            $out->line(Json::encode(Records::applicationJson($record, $state)));
        } else {
            $out->line("{$record['name']} is " . ($online ? 'online' : 'stopped'));
        }
        return $online ? 0 : 1;
    }

    public static function signal(array $arguments, int $signal, string $action, Io $io): int
    {
        [$name, $json] = self::parseNameJson($arguments, 'reload');
        $record = Records::byName($name);
        $state = Records::runningState($record) ?? throw new \RuntimeException("application \"{$name}\" has no master state");
        MasterState::signal($state, $signal);
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode(['name' => $name, 'pid' => $state['pid'], 'schemaVersion' => 1, 'stateCode' => Records::STATE_ONLINE]));
        } else {
            $out->line("Application {$name} is {$action} (PID {$state['pid']})");
        }
        return 0;
    }

    // ---- stop / restart / scale / delete ---------------------------------------

    public static function stop(array $arguments, Io $io): int
    {
        [$name, $json] = self::parseNameJson($arguments, 'stop');
        $paths = Paths::load();
        $path = $paths->application($name);
        $record = Records::read($path);
        $record['desiredStateCode'] = Records::STATE_STOPPED;
        $record['recoveryStateCode'] = Records::RECOVERY_DISABLED;
        $record['unstableRestartCount'] = 0;
        $record['nextRestartAtMillis'] = null;
        $record['consecutiveHealthFailures'] = 0;
        $record['healthStateCode'] = Records::HEALTH_DISABLED;
        Records::write($path, $record);
        $state = Records::runningState($record);
        if ($state === null) {
            return 0;
        }
        $forced = self::terminateMaster($state, $record['shutdownTimeoutMillis']);
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode(['forced' => $forced, 'name' => $name, 'schemaVersion' => 1, 'stateCode' => Records::STATE_STOPPED]));
        } elseif ($forced) {
            $out->line("Stopped {$name} (forced after {$record['shutdownTimeoutMillis']} ms)");
        } else {
            $out->line("Stopped {$name}");
        }
        return 0;
    }

    public static function restart(array $arguments, Io $io): int
    {
        [$name, $json] = self::parseNameJson($arguments, 'restart');
        $path = Paths::load()->application($name);
        $record = Records::resetRecovery(Records::read($path));
        Records::write($path, $record);
        return self::restartRecord($record, $json, true, $io);
    }

    /** restart_record(): stop the current master, relaunch the recorded command, wait for readiness. */
    public static function restartRecord(array $record, bool $json, bool $emit, ?Io $io): int
    {
        $name = $record['name'];
        $state = Records::runningState($record);
        $forced = $state !== null && self::terminateMaster($state, $record['shutdownTimeoutMillis']);
        if (count($record['command']) < 2) {
            throw new \RuntimeException("application \"{$name}\" has no restart command");
        }
        self::rotateLog($record['stdoutLog'], $record['logMaxBytes'], $record['logRetain']);
        self::rotateLog($record['stderrLog'], $record['logMaxBytes'], $record['logRetain']);
        $stdio = [0 => '/dev/null', 1 => Fs::secureAppendPath($record['stdoutLog']), 2 => Fs::secureAppendPath($record['stderrLog'])];
        try {
            $pid = self::spawnManaged(array_slice($record['command'], 1), $record['workingDirectory'], $name, $record['memoryMaxBytes'], $record['taskMaxCount'], $record['environmentFile'], $stdio, true);
        } catch (\RuntimeException $error) {
            throw new \RuntimeException("cannot restart \"{$name}\": {$error->getMessage()}");
        }
        $deadline = microtime(true) + 30.0;
        while (true) {
            $state = Records::runningState($record);
            if ($state !== null && MasterState::isRunning($state)) {
                break;
            }
            $code = Proc::wait($pid);
            if ($code !== null) {
                throw new \RuntimeException("application \"{$name}\" exited before restart readiness with " . Proc::describeStatus($code));
            }
            if (microtime(true) >= $deadline) {
                throw new \RuntimeException("application \"{$name}\" did not become ready after restart");
            }
            usleep(self::READINESS_POLL_MICROS);
        }
        if ($emit && $io !== null) {
            $out = Term::stdout($io);
            if ($json) {
                $application = Records::applicationJson($record, $state);
                $application['shutdownForced'] = $forced;
                ksort($application, SORT_STRING);
                $out->line(Json::encode($application));
            } elseif ($forced) {
                $out->line("Restarted {$name} (PID {$state['pid']}, previous master forced after {$record['shutdownTimeoutMillis']} ms)");
            } else {
                $out->line("Restarted {$name} (PID {$state['pid']})");
            }
        }
        return 0;
    }

    /** terminate_master(): SIGTERM, wait the graceful timeout, then SIGKILL. Returns whether it was forced. */
    public static function terminateMaster(array $state, int $gracefulTimeoutMillis): bool
    {
        if (!MasterState::isRunning($state)) {
            return false;
        }
        MasterState::signal($state, MasterState::STOP_SIGNAL);
        $deadline = microtime(true) + $gracefulTimeoutMillis / 1000;
        while (MasterState::isRunning($state) && microtime(true) < $deadline) {
            Pamd::reapChildren();
            usleep(50000);
        }
        if (!MasterState::isRunning($state)) {
            return false;
        }
        MasterState::signal($state, SIGKILL);
        $deadline = microtime(true) + Records::FORCED_SHUTDOWN_TIMEOUT_MILLIS / 1000;
        while (MasterState::isRunning($state) && microtime(true) < $deadline) {
            Pamd::reapChildren();
            usleep(50000);
        }
        if (MasterState::isRunning($state)) {
            throw new \RuntimeException("master PID {$state['pid']} remained alive after SIGKILL");
        }
        return true;
    }

    public static function scale(array $arguments, Io $io): int
    {
        $name = Validate::requiredUtf8($arguments[0] ?? null, 'scale application');
        Validate::name($name);
        $workers = Validate::requiredPositive($arguments[1] ?? null, 'scale workers');
        if ($workers > 256) {
            throw new \RuntimeException('scale workers cannot exceed 256');
        }
        $rest = array_slice($arguments, 2);
        $json = match (true) {
            $rest === [] => false,
            $rest === ['--json'] => true,
            default => throw new \RuntimeException('scale requires NAME WORKERS and optional --json'),
        };
        $path = Paths::load()->application($name);
        $record = Records::read($path);
        $record['command'] = self::setCommandOption($record['command'], '--workers', (string) $workers);
        Records::write($path, $record);
        self::restartRecord($record, $json, true, $io);
        return 0;
    }

    public static function delete(array $arguments, Io $io): int
    {
        [$name, $json] = self::parseNameJson($arguments, 'delete');
        $paths = Paths::load();
        $path = $paths->application($name);
        $record = Records::read($path);
        if (Records::isOnline($record)) {
            throw new \RuntimeException("application \"{$name}\" is online; stop it first");
        }
        if (!@unlink($path)) {
            throw new \RuntimeException('cannot delete application record: ' . Records::osError());
        }
        $history = $paths->resourceHistory($name);
        if (file_exists($history) && !@unlink($history)) {
            throw new \RuntimeException('cannot delete application resource history: ' . Records::osError());
        }
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode(['deleted' => true, 'name' => $name, 'schemaVersion' => 1]));
        } else {
            $out->line("Deleted {$name}");
        }
        return 0;
    }

    /** set_command_option(). */
    public static function setCommandOption(array $command, string $option, string $value): array
    {
        $index = array_search($option, $command, true);
        if ($index !== false && array_key_exists($index + 1, $command)) {
            $command[$index + 1] = $value;
            return $command;
        }
        $separator = array_search('--', $command, true);
        $separator = $separator === false ? count($command) : $separator;
        array_splice($command, $separator, 0, [$option, $value]);
        return $command;
    }

    /** set_command_flag(). */
    public static function setCommandFlag(array $command, string $option, bool $enabled): array
    {
        $separator = array_search('--', $command, true);
        $separator = $separator === false ? count($command) : $separator;
        $prefix = array_values(array_filter(array_slice($command, 0, $separator), static fn (string $argument): bool => $argument !== $option));
        if ($enabled) {
            $prefix[] = $option;
        }
        return [...$prefix, ...array_slice($command, $separator)];
    }

    /** set_command_options(). */
    public static function setCommandOptions(array $command, string $option, array $values): array
    {
        $separator = array_search('--', $command, true);
        $separator = $separator === false ? count($command) : $separator;
        $suffix = array_slice($command, $separator);
        $head = array_slice($command, 0, $separator);
        $kept = [];
        for ($i = 0, $n = count($head); $i < $n; $i++) {
            if ($head[$i] === $option) {
                $i++;
                continue;
            }
            $kept[] = $head[$i];
        }
        foreach ($values as $value) {
            array_push($kept, $option, $value);
        }
        return [...$kept, ...$suffix];
    }

    // ---- logs -------------------------------------------------------------------

    public static function logs(array $arguments, Io $io): int
    {
        $name = $query = null;
        $lines = 100;
        $errors = $both = $follow = $json = $includeRotated = false;
        for ($i = 0, $n = count($arguments); $i < $n; $i++) {
            $argument = $arguments[$i];
            switch ($argument) {
                case '--lines': $lines = Validate::requiredPositive($arguments[++$i] ?? null, '--lines'); break;
                case '--errors': $errors = true; break;
                case '--both': $both = true; break;
                case '--follow':
                case '-f': $follow = true; break;
                case '--json': $json = true; break;
                case '--query': $query = Validate::requiredUtf8($arguments[++$i] ?? null, '--query'); break;
                case '--include-rotated': $includeRotated = true; break;
                default:
                    if (str_starts_with($argument, '-')) {
                        throw new \RuntimeException("unknown logs option: {$argument}");
                    }
                    if ($name !== null) {
                        throw new \RuntimeException('logs accepts one application name');
                    }
                    $name = $argument;
            }
        }
        if ($name === null) {
            throw new \RuntimeException('logs requires an application name');
        }
        Validate::name($name);
        $record = Records::byName($name);
        if ($errors && $both) {
            throw new \RuntimeException('logs accepts either --errors or --both, not both');
        }
        if ($follow && ($json || $query !== null || $includeRotated)) {
            throw new \RuntimeException('logs --follow cannot be combined with structured query options');
        }
        if ($query !== null && ($query === '' || strlen($query) > 256 || strpbrk($query, "\0\n\r") !== false)) {
            throw new \RuntimeException('logs --query requires 1-256 characters without controls');
        }
        $streams = $both ? [[$record['stdoutLog'], 1], [$record['stderrLog'], 2]] : ($errors ? [[$record['stderrLog'], 2]] : [[$record['stdoutLog'], 1]]);
        $out = Term::stdout($io);
        if ($json || $query !== null || $includeRotated) {
            $limit = min($lines, 10000);
            $entries = [];
            $truncated = false;
            foreach ($streams as [$path, $stream]) {
                $files = [];
                if ($includeRotated) {
                    for ($index = $record['logRetain']; $index >= 1; $index--) {
                        $files[] = ["{$path}.{$index}", $index];
                    }
                }
                $files[] = [$path, 0];
                foreach ($files as [$file, $rotatedIndex]) {
                    if (!file_exists($file)) {
                        continue;
                    }
                    foreach (self::readLogLines($file) as $line) {
                        if ($query === null || str_contains($line, $query)) {
                            if (count($entries) === $limit) {
                                array_shift($entries);
                                $truncated = true;
                            }
                            $entries[] = ['line' => $line, 'rotatedIndex' => $rotatedIndex, 'streamCode' => $stream];
                        }
                    }
                }
            }
            if ($json) {
                $out->line(Json::encode(['entries' => $entries, 'name' => $name, 'query' => $query, 'schemaVersion' => 1, 'truncated' => $truncated]));
            } else {
                foreach ($entries as $entry) {
                    $out->line($entry['line']);
                }
            }
        } else {
            foreach ($streams as [$path]) {
                $text = self::readLogLines($path);
                foreach (array_slice($text, -min($lines, 100000)) as $line) {
                    $out->line($line);
                }
            }
        }
        if ($follow) {
            self::followLogs(array_column($streams, 0), $out);
        }
        return 0;
    }

    /** follow_logs(): append-only tail of the logs (200 ms polling, as Rust). */
    private static function followLogs(array $paths, Term $out): never
    {
        $length = static function (string $path): int {
            clearstatcache(true, $path);
            $stat = @lstat($path);
            return $stat !== false && ($stat['mode'] & 0170000) === 0100000 ? $stat['size'] : 0;
        };
        $offsets = array_map($length, $paths);
        while (true) {
            foreach ($paths as $index => $path) {
                $size = $length($path);
                if ($size < $offsets[$index]) {
                    $offsets[$index] = 0;
                }
                if ($size > $offsets[$index]) {
                    $file = self::openLogRead($path);
                    fseek($file, $offsets[$index]);
                    $bytes = stream_get_contents($file);
                    fclose($file);
                    $out->write((string) $bytes);
                    $offsets[$index] = $size;
                }
            }
            usleep(200000);
        }
    }

    /** read_log_lines(): the last 8 MiB of a regular log, lossy UTF-8, split into lines. */
    public static function readLogLines(string $path): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            throw new \RuntimeException("cannot inspect log {$path}: " . Records::osError());
        }
        if (($stat['mode'] & 0170000) !== 0100000) {
            throw new \RuntimeException("refusing non-regular log {$path}");
        }
        $file = self::openLogRead($path);
        $length = fstat($file)['size'];
        $window = min($length, 8 * 1024 * 1024);
        fseek($file, $length - $window);
        $bytes = stream_get_contents($file);
        fclose($file);
        if ($bytes === false) {
            throw new \RuntimeException("cannot read log {$path}");
        }
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            $bytes = mb_scrub($bytes, 'UTF-8');
        }
        return self::rustLines($bytes);
    }

    /** @return resource */
    private static function openLogRead(string $path)
    {
        if (is_link($path)) {
            throw new \RuntimeException("cannot open log {$path}: Too many levels of symbolic links (os error 40)");
        }
        $file = @fopen($path, 'r');
        if ($file === false) {
            throw new \RuntimeException("cannot open log {$path}: " . Records::osError());
        }
        return $file;
    }

    /** rotate_log(): <log> -> <log>.1 -> ... -> <log>.<retain> once it reaches max bytes. */
    public static function rotateLog(string $path, int $maxBytes, int $retain): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            return;
        }
        if (is_link($path)) {
            throw new \RuntimeException("refusing symlink log {$path}");
        }
        if ($stat['size'] < $maxBytes) {
            return;
        }
        for ($index = $retain; $index >= 1; $index--) {
            $source = $index === 1 ? $path : "{$path}." . ($index - 1);
            $destination = "{$path}.{$index}";
            if (file_exists($source)) {
                if (file_exists($destination) && !@unlink($destination)) {
                    throw new \RuntimeException(Records::osError());
                }
                if (!@rename($source, $destination)) {
                    throw new \RuntimeException("cannot rotate log {$path}: " . Records::osError());
                }
            }
        }
    }

    // ---- save / resurrect / startup ----------------------------------------------

    public static function save(array $arguments, Io $io): int
    {
        $json = self::parseJsonOnly($arguments, 'save');
        $paths = Paths::load();
        $saved = [
            'schemaVersion' => 1,
            'applications' => array_map(static fn (array $record): array => ['name' => $record['name'], 'desiredStateCode' => $record['desiredStateCode']], Records::all($paths)),
        ];
        Fs::writePrivateJson("{$paths->base}/dump.json", $saved);
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode($saved));
        } else {
            $out->line('Saved ' . count($saved['applications']) . ' applications');
        }
        return 0;
    }

    public static function resurrect(array $arguments, Io $io): int
    {
        $json = self::parseJsonOnly($arguments, 'resurrect');
        $restarted = self::resurrectSaved();
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode(['resurrected' => $restarted, 'schemaVersion' => 1]));
        } else {
            $out->line('Resurrected ' . count($restarted) . ' applications');
        }
        return 0;
    }

    /** resurrect_saved(): restart every saved application whose desired state is online. @return list<string> */
    public static function resurrectSaved(): array
    {
        $paths = Paths::load();
        $dump = Fs::readPrivateJson("{$paths->base}/dump.json");
        if (!is_array($dump) || !is_int($dump['schemaVersion'] ?? null) || !is_array($dump['applications'] ?? null)) {
            throw new \RuntimeException('invalid manager JSON: missing field `schemaVersion`');
        }
        if ($dump['schemaVersion'] !== 1 || count($dump['applications']) > Records::MAX_APPLICATIONS) {
            throw new \RuntimeException('unsupported or oversized saved process list');
        }
        $restarted = [];
        foreach ($dump['applications'] as $saved) {
            $name = (string) ($saved['name'] ?? '');
            Validate::name($name);
            if (($saved['desiredStateCode'] ?? 0) !== Records::STATE_ONLINE) {
                continue;
            }
            $path = $paths->application($name);
            $record = Records::resetRecovery(Records::read($path));
            Records::write($path, $record);
            if (Records::isOnline($record)) {
                continue;
            }
            self::restartRecord($record, false, false, null);
            $restarted[] = $name;
        }
        return $restarted;
    }

    public static function startup(array $arguments, Io $io): int
    {
        $install = match ($arguments) {
            [], ['--print'] => false,
            ['--install'] => true,
            default => throw new \RuntimeException('startup accepts --print or --install'),
        };
        $executable = realpath(Executable::path());
        if ($executable === false) {
            throw new \RuntimeException('cannot resolve PAM executable: No such file or directory (os error 2)');
        }
        $launcher = self::serviceLauncher($executable);
        $link = self::installedLink($launcher);
        $unit = self::systemdUnit($link ?? $launcher);
        $out = Term::stdout($io);
        if (!$install) {
            $out->write($unit);
            return 0;
        }
        $home = getenv('HOME');
        if (!is_string($home)) {
            throw new \RuntimeException('HOME is required for --install');
        }
        $directory = "{$home}/.config/systemd/user";
        Fs::ensureDirectory($directory);
        $path = "{$directory}/pamd.service";
        Fs::writePrivate($path, $unit);
        $out->line("Installed {$path}");
        if ($link === null) {
            $out->line("It runs {$launcher}: no pam link of the installer points to this release, so `pam self-update` does not move it.");
        }
        $out->line('Enable with: systemctl --user enable --now pamd.service');
        return 0;
    }

    /**
     * What `pam self-update` says once the new release is active: pamd and
     * the masters it launched keep the binary they started with, and a unit
     * written before 2.2.31 runs a versioned path. Nothing is restarted here
     * (the operator picks the moment); the lines say what to run.
     *
     * $binDirectory is the PAM_BIN_DIR the installer ran with, when the
     * update chose it; otherwise install.sh's own choice applies.
     *
     * @return list<string>
     */
    public static function updateNotice(?string $binDirectory = null): array
    {
        // install.sh's activation link, whose target is the new release.
        $directory = $binDirectory ?? self::activationDirectory();
        if ($directory === null) {
            return [];
        }
        $active = realpath(rtrim($directory, '/') . '/pam');
        $release = $active === false ? null : dirname($active, 2);
        $lines = [];
        try {
            $pid = Daemon::request(Daemon::PING)['pid'];
        } catch (\RuntimeException) {
            $pid = null;
        }
        if (is_int($pid)) {
            // Linux names the binary pamd runs; elsewhere a pamd that was
            // already running cannot be the release just installed.
            $binary = PHP_OS_FAMILY === 'Linux' ? @readlink("/proc/{$pid}/exe") : false;
            $current = is_string($binary) && $release !== null && str_starts_with($binary, $release . '/');
            if (!$current) {
                $lines[] = "pamd (PID {$pid}) and the applications it manages keep the release they started with. To move them:";
                $lines[] = '  pam daemon stop      (the applications keep running)';
                $lines[] = '  pam restart <app>    (starts the new pamd; repeat for each application of `pam ps`)';
            }
        }
        $unit = self::startupUnitPath();
        $command = $unit !== null ? self::unitCommand($unit) : null;
        if ($command !== null && !is_link($command)) {
            $lines[] = "{$unit} runs {$command}, so pamd starts that release at boot. To follow updates:";
            $lines[] = '  pam startup --install';
        }
        return $lines;
    }

    /** The program of a unit's ExecStart= line (systemdUnit()'s escaping undone), or null. */
    public static function unitCommand(string $unit): ?string
    {
        $text = @file_get_contents($unit);
        if (!is_string($text) || preg_match('/^ExecStart=(\S+)/m', $text, $match) !== 1) {
            return null;
        }
        return str_replace('%%', '%', str_replace('\\x20', ' ', $match[1]));
    }

    /** The systemd user unit that `pam startup --install` writes. */
    public static function startupUnitPath(): ?string
    {
        $home = getenv('HOME');
        return is_string($home) && $home !== '' ? "{$home}/.config/systemd/user/pamd.service" : null;
    }

    /**
     * The `pam` link the installer activates (install.sh: PAM_BIN_DIR, else
     * XDG_BIN_HOME, else ~/.local/bin; then any PATH entry) when it runs
     * $launcher. `pam self-update` repoints that link at the new release, so a
     * unit that runs it starts the active release; the resolved path would
     * keep the old one, and the installer deletes it two updates later.
     */
    public static function installedLink(string $launcher): ?string
    {
        $target = realpath($launcher);
        if ($target === false) {
            return null;
        }
        foreach (self::binDirectories() as $directory) {
            $link = rtrim($directory, '/') . '/pam';
            if (is_link($link) && realpath($link) === $target) {
                return $link;
            }
        }
        return null;
    }

    /**
     * The directory of the `pam` link install.sh activates: PAM_BIN_DIR, else
     * XDG_BIN_HOME, else ~/.local/bin (null without HOME).
     */
    public static function activationDirectory(): ?string
    {
        foreach (['PAM_BIN_DIR', 'XDG_BIN_HOME'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }
        $home = getenv('HOME');
        return is_string($home) && $home !== '' ? "{$home}/.local/bin" : null;
    }

    /** @return list<string> absolute directories, in install.sh's order, then PATH */
    public static function binDirectories(): array
    {
        $candidates = [];
        foreach (['PAM_BIN_DIR', 'XDG_BIN_HOME'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                $candidates[] = $value;
            }
        }
        $home = getenv('HOME');
        if (is_string($home) && $home !== '') {
            $candidates[] = "{$home}/.local/bin";
        }
        $path = getenv('PATH');
        foreach (is_string($path) ? explode(':', $path) : [] as $entry) {
            $candidates[] = $entry;
        }
        $directories = [];
        foreach ($candidates as $candidate) {
            if (str_starts_with($candidate, '/') && !in_array($candidate, $directories, true)) {
                $directories[] = $candidate;
            }
        }
        return $directories;
    }

    /**
     * systemd starts the service with a bare environment. A PAM distribution
     * keeps `bin/pam-run` next to `bin/pam` to export its PHP configuration
     * (`PHPRC`, `PHP_INI_SCAN_DIR`, `PAM_EXTENSION_DIR`), so the unit runs the
     * launcher, as the installed `pam` command does, whenever it exists.
     */
    public static function serviceLauncher(string $executable): string
    {
        $directory = dirname($executable);
        $candidates = [$directory . '/pam-run'];
        if (basename($executable) === 'pam-engine') {
            // The engine of a split distribution lives in libexec/.
            $candidates[] = dirname($directory) . '/bin/pam-run';
        }
        foreach ($candidates as $launcher) {
            if (is_file($launcher)) {
                return $launcher;
            }
        }
        return $executable;
    }

    public static function systemdUnit(string $executable): string
    {
        if (strpbrk($executable, "\n\r") !== false) {
            throw new \RuntimeException('PAM executable path cannot contain control characters');
        }
        $escaped = str_replace([' '], ['\\x20'], str_replace('%', '%%', $executable));
        return "[Unit]\nDescription=PAM per-user process manager\nAfter=network.target\n\n[Service]\nType=simple\nExecStart={$escaped} __pamd\nExecStop={$escaped} daemon stop\nRestart=on-failure\nRestartSec=1\nNoNewPrivileges=true\nPrivateTmp=true\nProtectSystem=strict\n\n[Install]\nWantedBy=default.target\n";
    }

    // ---- daemon -----------------------------------------------------------------------

    public static function daemon(array $arguments, Io $io): int
    {
        if (count($arguments) !== 1) {
            throw new \RuntimeException('daemon requires one of: start, status, stop');
        }
        $out = Term::stdout($io);
        switch ($arguments[0]) {
            case 'start':
                try {
                    Daemon::request(Daemon::PING);
                    $out->line('pamd is already online');
                    return 0;
                } catch (\RuntimeException) {
                }
                $response = Daemon::start();
                $out->line("pamd is online (PID {$response['pid']})");
                return 0;
            case 'status':
                try {
                    $response = Daemon::request(Daemon::PING);
                } catch (\RuntimeException) {
                    $out->line('pamd is stopped');
                    return 1;
                }
                $out->line("pamd is online (PID {$response['pid']})");
                return 0;
            case 'stop':
                $response = Daemon::request(Daemon::STOP);
                $out->line("pamd stopped (PID {$response['pid']})");
                return 0;
            default:
                throw new \RuntimeException('daemon requires one of: start, status, stop');
        }
    }

    public static function epochMillis(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
