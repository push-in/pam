<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Ops\Fs;
use Pam\Cli\Ops\Json;

/**
 * ApplicationRecord (src/process_manager.rs): `<state>/applications/<name>.json`.
 *
 * Records are arrays with the on-disk camelCase keys, always holding every
 * field (defaults filled) in the Rust struct order, so write() reproduces
 * serde's pretty output byte for byte.
 */
final class Records
{
    public const MAX_APPLICATIONS = 1024;
    public const DEFAULT_LOG_MAX_BYTES = 10485760;
    public const DEFAULT_LOG_RETAIN = 5;
    public const MAX_LOG_RETAIN = 100;
    public const DEFAULT_RESTART_DELAY_MILLIS = 250;
    public const DEFAULT_RESTART_BACKOFF_MAX_MILLIS = 15000;
    public const DEFAULT_MAX_UNSTABLE_RESTARTS = 10;
    public const DEFAULT_MIN_UPTIME_MILLIS = 30000;
    public const DEFAULT_HEALTH_INTERVAL_MILLIS = 5000;
    public const DEFAULT_HEALTH_TIMEOUT_MILLIS = 1000;
    public const DEFAULT_HEALTH_FAILURE_THRESHOLD = 3;
    public const MAX_HEALTH_START_PERIOD_MILLIS = 3600000;
    public const DEFAULT_SHUTDOWN_TIMEOUT_MILLIS = 20000;
    public const MIN_SHUTDOWN_TIMEOUT_MILLIS = 100;
    public const MAX_SHUTDOWN_TIMEOUT_MILLIS = 300000;
    public const FORCED_SHUTDOWN_TIMEOUT_MILLIS = 5000;

    public const KIND_RUNTIME = 1;
    public const KIND_LARAVEL_OCTANE = 2;
    public const STATE_ONLINE = 1;
    public const STATE_STOPPED = 2;
    public const RECOVERY_HEALTHY = 1;
    public const RECOVERY_BACKOFF = 2;
    public const RECOVERY_STABILIZING = 3;
    public const RECOVERY_CIRCUIT_OPEN = 4;
    public const RECOVERY_DISABLED = 5;
    public const HEALTH_DISABLED = 1;
    public const HEALTH_HEALTHY = 2;
    public const HEALTH_FAILING = 3;
    public const HEALTH_UNHEALTHY = 4;
    public const HEALTH_STARTING = 5;

    /** Struct field order => default (REQUIRED for fields without a serde default). */
    private const REQUIRED = "\0required";
    private const FIELDS = [
        'schemaVersion' => self::REQUIRED,
        'name' => self::REQUIRED,
        'kindCode' => self::REQUIRED,
        'workingDirectory' => self::REQUIRED,
        'command' => self::REQUIRED,
        'declarativeIdentitySha256' => null,
        'phpExtensions' => [],
        'phpExtensionIsolation' => false,
        'masterStateFile' => self::REQUIRED,
        'stdoutLog' => self::REQUIRED,
        'stderrLog' => self::REQUIRED,
        'logMaxBytes' => self::DEFAULT_LOG_MAX_BYTES,
        'logRetain' => self::DEFAULT_LOG_RETAIN,
        'memoryWarningBytes' => null,
        'taskWarningCount' => null,
        'memoryMaxBytes' => null,
        'taskMaxCount' => null,
        'environmentFile' => null,
        'shutdownTimeoutMillis' => self::DEFAULT_SHUTDOWN_TIMEOUT_MILLIS,
        'healthCheckAddress' => null,
        'healthCheckPath' => null,
        'healthCheckIntervalMillis' => self::DEFAULT_HEALTH_INTERVAL_MILLIS,
        'healthCheckTimeoutMillis' => self::DEFAULT_HEALTH_TIMEOUT_MILLIS,
        'healthCheckStartPeriodMillis' => 0,
        'healthCheckFailureThreshold' => self::DEFAULT_HEALTH_FAILURE_THRESHOLD,
        'consecutiveHealthFailures' => 0,
        'lastHealthCheckAtMillis' => null,
        'lastHealthSuccessAtMillis' => null,
        'healthStateCode' => self::HEALTH_DISABLED,
        'totalUnhealthyRestartCount' => 0,
        'desiredStateCode' => self::STATE_STOPPED,
        'autoRestart' => false,
        'restartDelayMillis' => self::DEFAULT_RESTART_DELAY_MILLIS,
        'restartBackoffMaxMillis' => self::DEFAULT_RESTART_BACKOFF_MAX_MILLIS,
        'maxUnstableRestarts' => self::DEFAULT_MAX_UNSTABLE_RESTARTS,
        'minUptimeMillis' => self::DEFAULT_MIN_UPTIME_MILLIS,
        'unstableRestartCount' => 0,
        'totalAutoRestartCount' => 0,
        'lastExitDetectedAtMillis' => null,
        'lastRecoveryStartedAtMillis' => null,
        'lastRecoveryReadyAtMillis' => null,
        'nextRestartAtMillis' => null,
        'recoveryStateCode' => self::RECOVERY_DISABLED,
        'createdAtMillis' => self::REQUIRED,
    ];

    /** Fills defaults and orders fields as the struct; unknown keys are dropped (serde ignores them). */
    public static function normalize(array $record): array
    {
        $normalized = [];
        foreach (self::FIELDS as $field => $default) {
            if (array_key_exists($field, $record) && !($record[$field] === null && $default === self::REQUIRED)) {
                $normalized[$field] = $record[$field];
            } elseif ($default === self::REQUIRED) {
                throw new \RuntimeException("invalid application record: missing field `{$field}`");
            } else {
                $normalized[$field] = $default;
            }
        }
        return $normalized;
    }

    /** read_record(): read, migrate schema 1, validate. @throws \RuntimeException */
    public static function read(string $path): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            throw new \RuntimeException("cannot read application record {$path}: " . self::osError());
        }
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > Fs::MAX_RECORD_BYTES) {
            throw new \RuntimeException("invalid application record {$path}");
        }
        try {
            $decoded = Json::decode((string) file_get_contents($path));
        } catch (\JsonException $error) {
            throw new \RuntimeException("invalid application record: {$error->getMessage()}");
        }
        if (!is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
            throw new \RuntimeException('invalid application record: expected a JSON object');
        }
        $record = self::normalize($decoded);
        self::checkTypes($record);
        if (!in_array($record['schemaVersion'], [1, 2], true) || $record['kindCode'] === 0 || $record['kindCode'] > 2) {
            throw new \RuntimeException('unsupported application record contract');
        }
        Validate::name($record['name']);
        if ($record['schemaVersion'] === 1) {
            $state = self::runningState($record);
            $online = $state !== null && MasterState::isRunning($state);
            $record['schemaVersion'] = 2;
            $record['desiredStateCode'] = $online ? self::STATE_ONLINE : self::STATE_STOPPED;
            $record['autoRestart'] = $online;
            $record['recoveryStateCode'] = $online ? self::RECOVERY_HEALTHY : self::RECOVERY_DISABLED;
        }
        if (!in_array($record['desiredStateCode'], [1, 2], true)
            || $record['recoveryStateCode'] < 1 || $record['recoveryStateCode'] > 5
            || $record['healthStateCode'] < 1 || $record['healthStateCode'] > 5) {
            throw new \RuntimeException('invalid application recovery state');
        }
        Validate::recoveryPolicy($record['restartDelayMillis'], $record['restartBackoffMaxMillis'], $record['maxUnstableRestarts'], $record['minUptimeMillis']);
        Validate::shutdownPolicy($record['shutdownTimeoutMillis']);
        if (($record['healthCheckAddress'] !== null) !== ($record['healthCheckPath'] !== null)) {
            throw new \RuntimeException('application health check address and path must be configured together');
        }
        $healthUrl = $record['healthCheckAddress'] !== null ? "http://{$record['healthCheckAddress']}{$record['healthCheckPath']}" : null;
        Validate::healthStartPeriod($record['healthCheckStartPeriodMillis'], $healthUrl !== null);
        Validate::healthPolicy($healthUrl, $record['healthCheckIntervalMillis'], $record['healthCheckTimeoutMillis'], $record['healthCheckFailureThreshold']);
        if ($healthUrl !== null && !$record['autoRestart']) {
            throw new \RuntimeException('application health checks require automatic restart');
        }
        return $record;
    }

    private static function checkTypes(array $record): void
    {
        foreach ($record as $field => $value) {
            $default = self::FIELDS[$field];
            $ok = match (true) {
                in_array($field, ['name', 'workingDirectory', 'masterStateFile', 'stdoutLog', 'stderrLog'], true) => is_string($value),
                $field === 'command' || $field === 'phpExtensions' => is_array($value) && array_is_list($value) && array_filter($value, 'is_string') === $value,
                is_bool($default) => is_bool($value),
                in_array($field, ['declarativeIdentitySha256', 'environmentFile', 'healthCheckAddress', 'healthCheckPath'], true) => $value === null || is_string($value),
                default => $value === null ? $default === null : is_int($value) && $value >= 0,
            };
            if (!$ok) {
                throw new \RuntimeException("invalid application record: invalid type for `{$field}`");
            }
        }
    }

    /** read_all_records(): every applications/*.json, sorted by file name. */
    public static function all(Paths $paths): array
    {
        $entries = @scandir($paths->applications);
        if ($entries === false) {
            throw new \RuntimeException(self::osError());
        }
        $entries = array_values(array_diff($entries, ['.', '..']));
        if (count($entries) > self::MAX_APPLICATIONS) {
            throw new \RuntimeException('manager state exceeds ' . self::MAX_APPLICATIONS . ' applications');
        }
        sort($entries, SORT_STRING);
        $records = [];
        foreach ($entries as $entry) {
            if (str_ends_with($entry, '.json') && strlen($entry) > 5) {
                $records[] = self::read("{$paths->applications}/{$entry}");
            }
        }
        return $records;
    }

    /** record(): one application by name. */
    public static function byName(string $name): array
    {
        Validate::name($name);
        return self::read(Paths::load()->application($name));
    }

    /** write_record(): pretty JSON, private, atomic. */
    public static function write(string $path, array $record): void
    {
        Fs::writePrivate($path, Json::pretty(self::normalize($record)));
    }

    /** running_state(): the master state, or null. */
    public static function runningState(array $record): ?array
    {
        return MasterState::tryRead($record['masterStateFile']);
    }

    public static function isOnline(array $record): bool
    {
        $state = self::runningState($record);
        return $state !== null && MasterState::isRunning($state);
    }

    public static function initialHealthState(bool $configured, int $startPeriodMillis): int
    {
        if (!$configured) {
            return self::HEALTH_DISABLED;
        }
        return $startPeriodMillis > 0 ? self::HEALTH_STARTING : self::HEALTH_HEALTHY;
    }

    /** reset_recovery(). */
    public static function resetRecovery(array $record): array
    {
        $record['desiredStateCode'] = self::STATE_ONLINE;
        $record['unstableRestartCount'] = 0;
        $record['nextRestartAtMillis'] = null;
        $record['recoveryStateCode'] = $record['autoRestart'] ? self::RECOVERY_HEALTHY : self::RECOVERY_DISABLED;
        $record['consecutiveHealthFailures'] = 0;
        $record['healthStateCode'] = self::initialHealthState($record['healthCheckAddress'] !== null, $record['healthCheckStartPeriodMillis']);
        return $record;
    }

    /** application_json(): the public JSON view (json!() => sorted keys). */
    public static function applicationJson(array $record, ?array $state): array
    {
        $online = $state !== null && MasterState::isRunning($state);
        $resources = $online ? ResourceMonitor::processTree($state['pid']) : ResourceMonitor::empty();
        $alert = self::resourceAlertState($record, $resources);
        if ($record['memoryMaxBytes'] === null && $record['taskMaxCount'] === null) {
            $enforcement = 2;
        } elseif (($record['memoryMaxBytes'] === null || ($resources['cgroupMemoryMaxBytes'] ?? null) === $record['memoryMaxBytes'])
            && ($record['taskMaxCount'] === null || ($resources['cgroupTaskMaxCount'] ?? null) === $record['taskMaxCount'])) {
            $enforcement = 1;
        } else {
            $enforcement = 3;
        }
        return Json::sorted([
            'schemaVersion' => 1,
            'name' => $record['name'],
            'kindCode' => $record['kindCode'],
            'stateCode' => $online ? self::STATE_ONLINE : self::STATE_STOPPED,
            'desiredStateCode' => $record['desiredStateCode'],
            'pid' => $state['pid'] ?? null,
            'workers' => $state['workers'] ?? null,
            'startedAtMillis' => $state['startedAtMillis'] ?? null,
            'workerStartup' => $state === null ? null : [
                'spawnSpreadMillis' => $state['workerSpawnSpreadMillis'],
                'spawnToReadyP95Millis' => $state['workerStartupP95Millis'],
                'spawnToReadyMaximumMillis' => $state['workerStartupMaxMillis'],
                'phaseP95Millis' => $state['workerStartupPhaseP95Millis'],
            ],
            'phpExtensions' => $record['phpExtensions'],
            'phpExtensionIsolation' => $record['phpExtensionIsolation'],
            'declarativeIdentitySha256' => $record['declarativeIdentitySha256'],
            'workingDirectory' => $record['workingDirectory'],
            'stdoutLog' => $record['stdoutLog'],
            'stderrLog' => $record['stderrLog'],
            'environmentFileConfigured' => $record['environmentFile'] !== null,
            'shutdownPolicy' => [
                'gracefulTimeoutMillis' => $record['shutdownTimeoutMillis'],
                'forcedTimeoutMillis' => self::FORCED_SHUTDOWN_TIMEOUT_MILLIS,
            ],
            'healthCheck' => [
                'configured' => $record['healthCheckAddress'] !== null,
                'stateCode' => $record['healthStateCode'],
                'intervalMillis' => $record['healthCheckIntervalMillis'],
                'timeoutMillis' => $record['healthCheckTimeoutMillis'],
                'startPeriodMillis' => $record['healthCheckStartPeriodMillis'],
                'failureThreshold' => $record['healthCheckFailureThreshold'],
                'consecutiveFailures' => $record['consecutiveHealthFailures'],
                'lastCheckedAtMillis' => $record['lastHealthCheckAtMillis'],
                'lastSuccessAtMillis' => $record['lastHealthSuccessAtMillis'],
                'totalUnhealthyRestartCount' => $record['totalUnhealthyRestartCount'],
            ],
            // json!() turns the ResourceSnapshot struct into a map too, so its keys are sorted as well.
            'resources' => $resources,
            'resourcePolicy' => [
                'memoryWarningBytes' => $record['memoryWarningBytes'],
                'taskWarningCount' => $record['taskWarningCount'],
                'memoryMaxBytes' => $record['memoryMaxBytes'],
                'taskMaxCount' => $record['taskMaxCount'],
                'enforcementCode' => $enforcement,
            ],
            'resourceAlertStateCode' => $alert,
            'recovery' => [
                'stateCode' => $record['recoveryStateCode'],
                'autoRestart' => $record['autoRestart'],
                'restartDelayMillis' => $record['restartDelayMillis'],
                'restartBackoffMaxMillis' => $record['restartBackoffMaxMillis'],
                'maxUnstableRestarts' => $record['maxUnstableRestarts'],
                'minUptimeMillis' => $record['minUptimeMillis'],
                'unstableRestartCount' => $record['unstableRestartCount'],
                'totalAutoRestartCount' => $record['totalAutoRestartCount'],
                'lastExitDetectedAtMillis' => $record['lastExitDetectedAtMillis'],
                'lastRecoveryStartedAtMillis' => $record['lastRecoveryStartedAtMillis'],
                'lastRecoveryReadyAtMillis' => $record['lastRecoveryReadyAtMillis'],
                'nextRestartAtMillis' => $record['nextRestartAtMillis'],
            ],
        ]);
    }

    /** resource_alert_state(). */
    public static function resourceAlertState(array $record, array $resources): int
    {
        if (!($resources['observed'] ?? false)) {
            return 5;
        }
        $memory = $record['memoryWarningBytes'] !== null && $resources['rssBytes'] >= $record['memoryWarningBytes'];
        $tasks = $record['taskWarningCount'] !== null && $resources['tasks'] >= $record['taskWarningCount'];
        return match (true) {
            !$memory && !$tasks => 1,
            $memory && !$tasks => 2,
            !$memory && $tasks => 3,
            default => 4,
        };
    }

    /** Rust io::Error text of the last failed filesystem call. */
    public static function osError(): string
    {
        $message = error_get_last()['message'] ?? '';
        if (str_contains($message, 'No such file or directory') || str_contains($message, 'stat failed')) {
            return 'No such file or directory (os error 2)';
        }
        if (str_contains($message, 'Permission denied')) {
            return 'Permission denied (os error 13)';
        }
        if (str_contains($message, 'Not a directory')) {
            return 'Not a directory (os error 20)';
        }
        return preg_replace('/^[a-z_]+\([^)]*\): /i', '', $message) ?: 'unknown error';
    }
}
