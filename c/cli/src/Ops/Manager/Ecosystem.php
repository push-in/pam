<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Doctor\ExtensionProfile;
use Pam\Cli\Io;
use Pam\Cli\Ops\Executable;
use Pam\Cli\Ops\Fs;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Proc;
use Pam\Cli\Ops\Term;

/**
 * Declarative pam.toml (src/process_manager.rs reconcile_ecosystem,
 * check_ecosystem): `pam plan`, `pam apply`, `pam config:check`.
 *
 *   schema_version = 1
 *   [applications.<name>]
 *   kind_code = 1            # 1 runtime script, 2 Laravel Octane
 *   script = "index.php"     # workers, cwd, arguments, autostart, env_file, health_check_*, ...
 */
final class Ecosystem
{
    private const CREATED = 1;
    private const UNCHANGED = 2;
    private const SCALED = 3;
    private const RESTARTED = 4;
    private const DISABLED = 5;
    private const POLICY_UPDATED = 6;
    private const RESOURCE_LIMITS_UPDATED = 7;
    private const REPLACED = 8;

    /** EcosystemApplication fields (declaration order) => [type, default]. */
    private const APPLICATION_FIELDS = [
        'kind_code' => ['u8', null],
        'script' => ['?path', null],
        'workers' => ['usize', 1],
        'cwd' => ['path', '.'],
        'arguments' => ['strings', []],
        'php_extensions' => ['strings', []],
        'php_extension_profile' => ['?profile', null],
        'autostart' => ['bool', true],
        'env_file' => ['?path', null],
        'shutdown_timeout_millis' => ['u64', Records::DEFAULT_SHUTDOWN_TIMEOUT_MILLIS],
        'health_check_url' => ['?string', null],
        'health_check_interval_millis' => ['u64', Records::DEFAULT_HEALTH_INTERVAL_MILLIS],
        'health_check_timeout_millis' => ['u64', Records::DEFAULT_HEALTH_TIMEOUT_MILLIS],
        'health_check_start_period_millis' => ['u64', 0],
        'health_check_failure_threshold' => ['u32', Records::DEFAULT_HEALTH_FAILURE_THRESHOLD],
        'auto_restart' => ['bool', true],
        'restart_delay_millis' => ['u64', Records::DEFAULT_RESTART_DELAY_MILLIS],
        'restart_backoff_max_millis' => ['u64', Records::DEFAULT_RESTART_BACKOFF_MAX_MILLIS],
        'max_unstable_restarts' => ['u32', Records::DEFAULT_MAX_UNSTABLE_RESTARTS],
        'min_uptime_millis' => ['u64', Records::DEFAULT_MIN_UPTIME_MILLIS],
        'memory_warning_bytes' => ['?u64', null],
        'task_warning_count' => ['?u64', null],
        'memory_max_bytes' => ['?u64', null],
        'task_max_count' => ['?u64', null],
    ];

    private const PROFILE_FIELDS = [
        'kind_code' => ['u8', null],
        'manifest_sha256' => ['string', null],
        'lock_sha256' => ['string', null],
        'lock_content_hash' => ['string', null],
        'extensions' => ['strings', []],
    ];

    /** plan (apply = false) / apply (apply = true). */
    public static function reconcile(array $arguments, bool $apply, Io $io): int
    {
        $commandName = $apply ? 'apply' : 'plan';
        [$path, $json] = self::parseConfigArguments($arguments, $commandName);
        [$config, $root, $configurationSha256] = self::load($path);
        $paths = $apply ? Paths::load() : Paths::locate();
        $results = [];
        foreach ($config['applications'] as $name => $application) {
            [$extensions, $isolation] = self::validateApplication($root, $name, $application);
            $environmentFile = $application['env_file'] !== null ? Manager::resolveEnvironmentFile($root, $application['env_file']) : null;
            $healthCheck = Validate::healthPolicy($application['health_check_url'], $application['health_check_interval_millis'], $application['health_check_timeout_millis'], $application['health_check_failure_threshold']);
            Validate::shutdownPolicy($application['shutdown_timeout_millis']);
            Validate::healthStartPeriod($application['health_check_start_period_millis'], $healthCheck !== null);
            $identity = self::structuralIdentity($root, $name, $application);
            $recordPath = $paths->application($name);
            if (!$application['autostart']) {
                if ($apply && file_exists($recordPath)) {
                    self::runReconcile(['stop', $name], $name, null);
                }
                $action = self::DISABLED;
            } elseif (!file_exists($recordPath)) {
                if ($apply) {
                    self::launch($root, $name, $application, $extensions, $isolation, $environmentFile, $identity, $recordPath);
                }
                $action = self::CREATED;
            } else {
                $record = Records::read($recordPath);
                if ($record['declarativeIdentitySha256'] !== $identity) {
                    if ($apply) {
                        self::replace($root, $name, $application, $extensions, $isolation, $environmentFile, $identity, $recordPath, $record);
                    }
                    $action = self::REPLACED;
                } else {
                    $action = self::reconcileExisting($record, $recordPath, $name, $application, $extensions, $isolation, $environmentFile, $healthCheck, $apply);
                }
            }
            $results[] = ['actionCode' => $action, 'name' => $name, 'structuralIdentitySha256' => $identity];
        }
        $changes = count(array_filter($results, static fn (array $result): bool => $result['actionCode'] !== self::UNCHANGED));
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode([
                'applied' => $apply,
                'changeCount' => $changes,
                'configurationSha256' => $configurationSha256,
                'modeCode' => $apply ? 2 : 1,
                'results' => $results,
                'schemaVersion' => 1,
            ]));
        } else {
            $out->line(($apply ? 'Applied' : 'Planned') . ' ' . count($results) . " applications from {$path}");
            foreach ($results as $result) {
                $out->line("{$result['name']}\taction {$result['actionCode']}");
            }
        }
        return 0;
    }

    private static function reconcileExisting(array $record, string $recordPath, string $name, array $application, array $extensions, bool $isolation, ?string $environmentFile, ?array $healthCheck, bool $apply): int
    {
        $limitUpdated = $record['memoryMaxBytes'] !== $application['memory_max_bytes'] || $record['taskMaxCount'] !== $application['task_max_count'];
        $environmentUpdated = $record['environmentFile'] !== $environmentFile;
        $extensionsUpdated = $record['phpExtensions'] !== $extensions;
        $isolationUpdated = $record['phpExtensionIsolation'] !== $isolation;
        $healthUpdated = $record['healthCheckAddress'] !== ($healthCheck[0] ?? null)
            || $record['healthCheckPath'] !== ($healthCheck[1] ?? null)
            || $record['healthCheckIntervalMillis'] !== $application['health_check_interval_millis']
            || $record['healthCheckTimeoutMillis'] !== $application['health_check_timeout_millis']
            || $record['healthCheckStartPeriodMillis'] !== $application['health_check_start_period_millis']
            || $record['healthCheckFailureThreshold'] !== $application['health_check_failure_threshold'];
        $policyUpdated = $record['memoryWarningBytes'] !== $application['memory_warning_bytes']
            || $record['taskWarningCount'] !== $application['task_warning_count']
            || $record['autoRestart'] !== $application['auto_restart']
            || $record['restartDelayMillis'] !== $application['restart_delay_millis']
            || $record['restartBackoffMaxMillis'] !== $application['restart_backoff_max_millis']
            || $record['maxUnstableRestarts'] !== $application['max_unstable_restarts']
            || $record['minUptimeMillis'] !== $application['min_uptime_millis']
            || $record['shutdownTimeoutMillis'] !== $application['shutdown_timeout_millis'];
        if ($policyUpdated || $limitUpdated || $environmentUpdated || $healthUpdated || $extensionsUpdated || $isolationUpdated) {
            $record['memoryWarningBytes'] = $application['memory_warning_bytes'];
            $record['taskWarningCount'] = $application['task_warning_count'];
            $record['memoryMaxBytes'] = $application['memory_max_bytes'];
            $record['taskMaxCount'] = $application['task_max_count'];
            $record['autoRestart'] = $application['auto_restart'];
            $record['restartDelayMillis'] = $application['restart_delay_millis'];
            $record['restartBackoffMaxMillis'] = $application['restart_backoff_max_millis'];
            $record['maxUnstableRestarts'] = $application['max_unstable_restarts'];
            $record['minUptimeMillis'] = $application['min_uptime_millis'];
            $record['shutdownTimeoutMillis'] = $application['shutdown_timeout_millis'];
            $record['environmentFile'] = $environmentFile;
            $record['phpExtensions'] = $extensions;
            $record['phpExtensionIsolation'] = $isolation;
            $record['command'] = Manager::setCommandFlag($record['command'], '--isolate-php-extensions', $isolation);
            $record['command'] = Manager::setCommandOptions($record['command'], '--php-extension', $extensions);
            $record['healthCheckAddress'] = $healthCheck[0] ?? null;
            $record['healthCheckPath'] = $healthCheck[1] ?? null;
            $record['healthCheckIntervalMillis'] = $application['health_check_interval_millis'];
            $record['healthCheckTimeoutMillis'] = $application['health_check_timeout_millis'];
            $record['healthCheckStartPeriodMillis'] = $application['health_check_start_period_millis'];
            $record['healthCheckFailureThreshold'] = $application['health_check_failure_threshold'];
            $record['consecutiveHealthFailures'] = 0;
            $record['lastHealthCheckAtMillis'] = null;
            $record['healthStateCode'] = Records::initialHealthState($record['healthCheckAddress'] !== null, $record['healthCheckStartPeriodMillis']);
            if (!$record['autoRestart']) {
                $record['recoveryStateCode'] = Records::RECOVERY_DISABLED;
                $record['nextRestartAtMillis'] = null;
            }
            if ($apply) {
                Records::write($recordPath, $record);
            }
        }
        $state = Records::runningState($record);
        $running = $state !== null && MasterState::isRunning($state);
        if (($limitUpdated || $environmentUpdated || $healthUpdated || $extensionsUpdated || $isolationUpdated) && $running) {
            if ($apply) {
                Manager::restartRecord($record, false, false, null);
            }
            return $limitUpdated ? self::RESOURCE_LIMITS_UPDATED : self::RESTARTED;
        }
        if (!$running) {
            if ($apply) {
                self::runReconcile(['restart', $name], $name, null);
            }
            return self::RESTARTED;
        }
        if ($state['workers'] !== $application['workers']) {
            if ($apply) {
                self::runReconcile(['scale', $name, (string) $application['workers']], $name, null);
            }
            return self::SCALED;
        }
        return $policyUpdated ? self::POLICY_UPDATED : self::UNCHANGED;
    }

    public static function check(array $arguments, Io $io): int
    {
        [$path, $json] = self::parseConfigArguments($arguments, 'config:check');
        [$config, $root] = self::load($path);
        foreach ($config['applications'] as $name => $application) {
            self::validateApplication($root, $name, $application);
        }
        $count = count($config['applications']);
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode(['applications' => $count, 'schemaVersion' => 1, 'valid' => true]));
        } else {
            $out->line("{$path} is valid ({$count} applications)");
        }
        return 0;
    }

    /** @return array{0: string, 1: bool} */
    private static function parseConfigArguments(array $arguments, string $command): array
    {
        $path = null;
        $json = false;
        foreach ($arguments as $argument) {
            if ($argument === '--json') {
                $json = true;
            } elseif (str_starts_with($argument, '-') || $path !== null) {
                throw new \RuntimeException("{$command} accepts a pam.toml path and optional --json");
            } else {
                $path = $argument;
            }
        }
        return [$path ?? 'pam.toml', $json];
    }

    /** load_ecosystem(): [config, root directory, sha256 of the text]. */
    private static function load(string $path): array
    {
        if (is_link($path)) {
            throw new \RuntimeException("refusing symlink ecosystem configuration {$path}");
        }
        $resolved = realpath($path);
        if ($resolved === false) {
            throw new \RuntimeException("cannot resolve {$path}: No such file or directory (os error 2)");
        }
        clearstatcache(true, $resolved);
        if (!is_file($resolved) || filesize($resolved) > Fs::MAX_RECORD_BYTES) {
            throw new \RuntimeException("invalid ecosystem configuration {$resolved}");
        }
        $text = @file_get_contents($resolved);
        if ($text === false) {
            throw new \RuntimeException("cannot read {$resolved}: " . Records::osError());
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new \RuntimeException("cannot read {$resolved}: stream did not contain valid UTF-8");
        }
        $sha256 = hash('sha256', $text);
        try {
            $config = self::decode($text, Toml::parse($text));
        } catch (TomlError $error) {
            throw new \RuntimeException("invalid pam.toml: {$error->getMessage()}");
        }
        if ($config['schema_version'] !== 1 || $config['applications'] === [] || count($config['applications']) > Records::MAX_APPLICATIONS) {
            throw new \RuntimeException('pam.toml requires schema_version = 1 and 1-1024 applications');
        }
        return [$config, dirname($resolved), $sha256];
    }

    // ---- serde-style typed decoding ---------------------------------------------

    private static function decode(string $source, array $document): array
    {
        $config = self::decodeStruct($source, $document, ['schema_version' => ['u8', null], 'applications' => ['map', null]], null);
        $applications = [];
        foreach ($config['applications']['entries'] as $name => $entry) {
            $applications[$name] = self::decodeStruct($source, $entry['node'], self::APPLICATION_FIELDS, 'struct EcosystemApplication');
        }
        ksort($applications, SORT_STRING);
        $config['applications'] = $applications;
        return $config;
    }

    private static function decodeStruct(string $source, array $node, array $fields, ?string $expected): array
    {
        if ($node['kind'] !== 'table') {
            self::fail($source, $node['span'], 'invalid type: ' . self::unexpected($node) . ", expected {$expected}");
        }
        $decoded = [];
        foreach ($node['entries'] as $key => $entry) {
            if (!array_key_exists($key, $fields)) {
                self::fail($source, $entry['key'], "unknown field `{$key}`, " . self::expectedFields(array_keys($fields)));
            }
            $decoded[$key] = self::decodeValue($source, $entry['node'], $fields[$key][0]);
        }
        $result = [];
        foreach ($fields as $field => [$type, $default]) {
            if (array_key_exists($field, $decoded)) {
                $result[$field] = $decoded[$field];
            } elseif ($default === null && !str_starts_with($type, '?')) {
                self::fail($source, $node['span'], "missing field `{$field}`");
            } else {
                $result[$field] = $default;
            }
        }
        return $result;
    }

    private static function decodeValue(string $source, array $node, string $type): mixed
    {
        $optional = str_starts_with($type, '?');
        $type = ltrim($type, '?');
        $limits = ['u8' => 255, 'u32' => 4294967295, 'u64' => PHP_INT_MAX, 'usize' => PHP_INT_MAX];
        if (isset($limits[$type])) {
            if ($node['kind'] !== 'integer') {
                self::fail($source, $node['span'], 'invalid type: ' . self::unexpected($node) . ", expected {$type}");
            }
            if ($node['value'] < 0 || $node['value'] > $limits[$type]) {
                self::fail($source, $node['span'], "invalid value: integer `{$node['value']}`, expected {$type}");
            }
            return $node['value'];
        }
        return match ($type) {
            'bool' => $node['kind'] === 'boolean' ? $node['value'] : self::fail($source, $node['span'], 'invalid type: ' . self::unexpected($node) . ', expected a boolean'),
            'string' => $node['kind'] === 'string' ? $node['value'] : self::fail($source, $node['span'], 'invalid type: ' . self::unexpected($node) . ', expected a string'),
            'path' => $node['kind'] === 'string' ? $node['value'] : self::fail($source, $node['span'], 'invalid type: ' . self::unexpected($node) . ', expected path string'),
            'strings' => self::decodeStrings($source, $node),
            'map' => $node['kind'] === 'table' ? $node : self::fail($source, $node['span'], 'invalid type: ' . self::unexpected($node) . ', expected a map'),
            'profile' => self::decodeStruct($source, $node, self::PROFILE_FIELDS, 'struct EcosystemPhpExtensionProfile'),
            default => throw new \LogicException("unknown type {$type}" . ($optional ? '?' : '')),
        };
    }

    private static function decodeStrings(string $source, array $node): array
    {
        if ($node['kind'] !== 'array' || array_is_list($node['value']) === false) {
            self::fail($source, $node['span'], 'invalid type: ' . self::unexpected($node) . ', expected a sequence');
        }
        $values = [];
        foreach ($node['value'] as $item) {
            if ($item['kind'] !== 'string') {
                self::fail($source, $item['span'], 'invalid type: ' . self::unexpected($item) . ', expected a string');
            }
            $values[] = $item['value'];
        }
        return $values;
    }

    /** serde's Unexpected display. */
    private static function unexpected(array $node): string
    {
        return match ($node['kind']) {
            'string', 'datetime' => 'string ' . Json::encode((string) $node['value']),
            'integer' => "integer `{$node['value']}`",
            'float' => 'floating point `' . (is_finite($node['value']) && floor($node['value']) === $node['value'] ? sprintf('%.1f', $node['value']) : $node['value']) . '`',
            'boolean' => 'boolean `' . ($node['value'] ? 'true' : 'false') . '`',
            'array' => 'sequence',
            default => 'map',
        };
    }

    private static function expectedFields(array $fields): string
    {
        $quoted = array_map(static fn (string $field): string => "`{$field}`", $fields);
        if (count($quoted) === 1) {
            return "expected {$quoted[0]}";
        }
        if (count($quoted) === 2) {
            return "expected {$quoted[0]} or {$quoted[1]}";
        }
        return 'expected one of ' . implode(', ', $quoted);
    }

    private static function fail(string $source, array $span, string $message): never
    {
        throw new TomlError(Toml::render($source, $span, $message));
    }

    // ---- validation -------------------------------------------------------------------

    /** validate_ecosystem_application(): [effective PHP extensions, isolation]. */
    private static function validateApplication(string $root, string $name, array $application): array
    {
        Validate::name($name);
        $quoted = Json::encode($name);
        if (!in_array($application['kind_code'], [1, 2], true)) {
            throw new \RuntimeException("application {$quoted} kind_code must be 1 or 2");
        }
        if ($application['workers'] === 0 || $application['workers'] > 256) {
            throw new \RuntimeException("application {$quoted} workers must be 1-256");
        }
        Validate::resourcePolicy($application['memory_warning_bytes'], $application['task_warning_count'], $application['memory_max_bytes'], $application['task_max_count'], "application {$quoted}");
        Validate::recoveryPolicy($application['restart_delay_millis'], $application['restart_backoff_max_millis'], $application['max_unstable_restarts'], $application['min_uptime_millis']);
        Validate::shutdownPolicy($application['shutdown_timeout_millis']);
        Validate::healthStartPeriod($application['health_check_start_period_millis'], $application['health_check_url'] !== null);
        if ($application['env_file'] !== null) {
            Manager::resolveEnvironmentFile($root, $application['env_file']);
        }
        Validate::healthPolicy($application['health_check_url'], $application['health_check_interval_millis'], $application['health_check_timeout_millis'], $application['health_check_failure_threshold']);
        if ($application['health_check_url'] !== null && !$application['auto_restart']) {
            throw new \RuntimeException("application {$quoted} health checks require auto_restart = true");
        }
        if ($application['kind_code'] === Records::KIND_LARAVEL_OCTANE && $application['script'] !== null) {
            throw new \RuntimeException("Laravel application {$quoted} cannot set script");
        }
        $target = self::target($root, $name, $application);
        if (!self::beneath($target, $root) || !is_file($target)) {
            throw new \RuntimeException("application {$quoted} target must be a regular file beneath {$root}");
        }
        foreach ($application['arguments'] as $argument) {
            if (strpbrk($argument, "\0\n\r") !== false) {
                throw new \RuntimeException("application {$quoted} contains invalid argument controls");
            }
        }
        if (count($application['php_extensions']) > 64) {
            throw new \RuntimeException("application {$quoted} cannot select more than 64 PHP extensions");
        }
        foreach ($application['php_extensions'] as $extension) {
            Manager::validatePhpExtension($extension);
        }
        $profile = $application['php_extension_profile'];
        if ($profile !== null && $application['php_extensions'] !== []) {
            throw new \RuntimeException("application {$quoted} cannot combine php_extensions with php_extension_profile");
        }
        if ($profile === null) {
            $extensions = Manager::normalizedPhpExtensions($application['php_extensions']);
            return [$extensions, $extensions !== []];
        }
        if (!in_array($profile['kind_code'], [1, 2], true)) {
            throw new \RuntimeException("application {$quoted} php_extension_profile kind_code must be 1 or 2");
        }
        foreach (['manifest_sha256' => 64, 'lock_sha256' => 64, 'lock_content_hash' => 32] as $field => $length) {
            if (strlen($profile[$field]) !== $length || !preg_match('/^[0-9a-f]*$/', $profile[$field])) {
                throw new \RuntimeException("application {$quoted} php_extension_profile {$field} must be {$length} lowercase hexadecimal characters");
            }
        }
        if (count($profile['extensions']) > 64) {
            throw new \RuntimeException("application {$quoted} php_extension_profile cannot select more than 64 extensions");
        }
        foreach ($profile['extensions'] as $extension) {
            Manager::validatePhpExtension($extension);
        }
        if (Manager::normalizedPhpExtensions($profile['extensions']) !== $profile['extensions']) {
            throw new \RuntimeException("application {$quoted} php_extension_profile extensions must be sorted and unique");
        }
        $cwd = self::scopedCwd($root, $application['cwd']);
        $key = $cwd . "\0" . $profile['kind_code'];
        if (!isset(self::$profiles[$key])) {
            try {
                self::$profiles[$key] = ExtensionProfile::derive($cwd, $profile['kind_code'] === 2);
            } catch (\RuntimeException $error) {
                throw new \RuntimeException("application {$quoted} PHP extension profile failed: {$error->getMessage()}");
            }
        }
        $derived = self::$profiles[$key];
        if (!$derived['ready']) {
            throw new \RuntimeException("application {$quoted} PHP extension profile is not ready; missing: " . implode(', ', $derived['missingExtensions']));
        }
        foreach (['manifest_sha256' => 'manifestSha256', 'lock_sha256' => 'lockSha256', 'lock_content_hash' => 'lockContentHash'] as $field => $actual) {
            if ($profile[$field] !== $derived[$actual]) {
                $dev = $profile['kind_code'] === 1 ? '--no-dev ' : '';
                throw new \RuntimeException("application {$quoted} PHP extension profile drifted at {$field}; run `pam extensions {$cwd} {$dev}--toml`, review the result, and update pam.toml explicitly");
            }
        }
        if ($profile['extensions'] !== $derived['selectedExtensions']) {
            throw new \RuntimeException("application {$quoted} PHP extension profile drifted at extensions; pinned " . self::debugList($profile['extensions']) . ', derived ' . self::debugList($derived['selectedExtensions']));
        }
        return [$derived['selectedExtensions'], true];
    }

    /** Derived profiles per (cwd, kind_code), as process_manager.rs profile_cache. */
    private static array $profiles = [];

    /** A Rust `{:?}` of a Vec<String>. */
    private static function debugList(array $values): string
    {
        return '[' . implode(', ', array_map(static fn (string $value): string => '"' . addcslashes($value, "\"\\") . '"', $values)) . ']';
    }

    /** scoped_cwd(). */
    private static function scopedCwd(string $root, string $cwd): string
    {
        $resolved = realpath(str_starts_with($cwd, '/') ? $cwd : "{$root}/{$cwd}");
        if ($resolved === false) {
            throw new \RuntimeException('cannot resolve service cwd: No such file or directory (os error 2)');
        }
        if (!self::beneath($resolved, $root)) {
            throw new \RuntimeException('service cwd must stay beneath the pam.toml directory');
        }
        return $resolved;
    }

    private static function target(string $root, string $name, array $application): string
    {
        $cwd = self::scopedCwd($root, $application['cwd']);
        $script = $application['kind_code'] === Records::KIND_LARAVEL_OCTANE ? 'artisan' : ($application['script'] ?? 'index.php');
        $target = str_starts_with($script, '/') ? $script : "{$cwd}/{$script}";
        $resolved = realpath($target);
        if ($resolved === false) {
            throw new \RuntimeException('application ' . Json::encode($name) . " cannot resolve target {$target}: No such file or directory (os error 2)");
        }
        return $resolved;
    }

    /** Path::starts_with(): whole components. */
    private static function beneath(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }

    /** ecosystem_structural_identity(): sha256 of the canonical (sorted-key) JSON definition. */
    private static function structuralIdentity(string $root, string $name, array $application): string
    {
        $cwd = self::scopedCwd($root, $application['cwd']);
        $target = self::target($root, $name, $application);
        return hash('sha256', Json::encode([
            'arguments' => $application['arguments'],
            'kindCode' => $application['kind_code'],
            'schemaVersion' => 1,
            'target' => $target,
            'workingDirectory' => $cwd,
        ]));
    }

    // ---- apply -------------------------------------------------------------------------

    /** run_reconcile_command(): `pam <arguments>`; a failure carries its stderr. */
    private static function runReconcile(array $arguments, string $name, ?string $cwd): void
    {
        try {
            $result = Proc::capture([...Executable::self(), ...$arguments], $cwd);
        } catch (\RuntimeException $error) {
            throw new \RuntimeException('cannot reconcile ' . Json::encode($name) . ": {$error->getMessage()}");
        }
        if ($result['code'] !== 0) {
            throw new \RuntimeException('cannot reconcile ' . Json::encode($name) . ': ' . trim(mb_scrub($result['stderr'], 'UTF-8')));
        }
    }

    private static function launch(string $root, string $name, array $application, array $extensions, bool $isolation, ?string $environmentFile, string $identity, string $recordPath): void
    {
        $arguments = ['up', '--name', $name, '--workers', (string) $application['workers']];
        if ($isolation) {
            $arguments[] = '--isolate-php-extensions';
        }
        foreach ($extensions as $extension) {
            array_push($arguments, '--php-extension', $extension);
        }
        if ($environmentFile !== null) {
            array_push($arguments, '--env-file', $environmentFile);
        }
        if ($application['health_check_url'] !== null) {
            array_push(
                $arguments,
                '--health-check-url', $application['health_check_url'],
                '--health-check-interval-ms', (string) $application['health_check_interval_millis'],
                '--health-check-timeout-ms', (string) $application['health_check_timeout_millis'],
                '--health-check-start-period-ms', (string) $application['health_check_start_period_millis'],
                '--health-check-failures', (string) $application['health_check_failure_threshold'],
            );
        }
        if (!$application['auto_restart']) {
            $arguments[] = '--no-autorestart';
        }
        array_push(
            $arguments,
            '--shutdown-timeout-ms', (string) $application['shutdown_timeout_millis'],
            '--restart-delay-ms', (string) $application['restart_delay_millis'],
            '--restart-backoff-max-ms', (string) $application['restart_backoff_max_millis'],
            '--max-unstable-restarts', (string) $application['max_unstable_restarts'],
            '--min-uptime-ms', (string) $application['min_uptime_millis'],
        );
        foreach (['--memory-warning-bytes' => 'memory_warning_bytes', '--task-warning-count' => 'task_warning_count', '--memory-max-bytes' => 'memory_max_bytes', '--task-max-count' => 'task_max_count'] as $flag => $field) {
            if ($application[$field] !== null) {
                array_push($arguments, $flag, (string) $application[$field]);
            }
        }
        if ($application['kind_code'] === Records::KIND_RUNTIME) {
            $arguments[] = $application['script'] ?? 'index.php';
        }
        if ($application['arguments'] !== []) {
            array_push($arguments, '--', ...$application['arguments']);
        }
        self::runReconcile($arguments, $name, self::scopedCwd($root, $application['cwd']));
        $record = Records::read($recordPath);
        $record['declarativeIdentitySha256'] = $identity;
        Records::write($recordPath, $record);
    }

    private static function replace(string $root, string $name, array $application, array $extensions, bool $isolation, ?string $environmentFile, string $identity, string $recordPath, array $previous): void
    {
        $wasRunning = Records::isOnline($previous);
        try {
            if ($wasRunning) {
                self::runReconcile(['stop', $name], $name, null);
            }
            self::runReconcile(['delete', $name], $name, null);
            self::launch($root, $name, $application, $extensions, $isolation, $environmentFile, $identity, $recordPath);
        } catch (\RuntimeException $error) {
            $quoted = Json::encode($name);
            Records::write($recordPath, $previous);
            if ($wasRunning) {
                try {
                    Manager::restartRecord($previous, false, false, null);
                } catch (\RuntimeException $rollback) {
                    throw new \RuntimeException("structural replacement of {$quoted} failed: {$error->getMessage()}; rollback also failed: {$rollback->getMessage()}");
                }
            }
            throw new \RuntimeException("structural replacement of {$quoted} failed and the previous definition was restored: {$error->getMessage()}");
        }
    }
}
