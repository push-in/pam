<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Io;
use Pam\Cli\Ops\Executable;
use Pam\Cli\Ops\Fs;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Proc;
use Pam\Cli\Ops\Term;

/**
 * The release traffic commands of src/process_manager.rs and the config and
 * metrics contracts of src/traffic.rs.
 *
 * Config <state>/traffic/<name>.json (TrafficConfig, private pretty JSON),
 * metrics <state>/traffic/<name>.metrics.json (TrafficMetrics, written by the
 * ingress), ready state <state>/runtime/traffic-<name>.json (a MasterState).
 * The ingress is a detached `pam __traffic_proxy CONFIG STATE METRICS`
 * (c/src/traffic_proxy.c). Throws \RuntimeException.
 */
final class Traffic
{
    public const MAX_CONFIG_BYTES = 65536;
    public const MAX_TLS_FILE_BYTES = 4194304;
    public const PHASE_STABLE = 1;
    public const PHASE_EVALUATING = 2;
    public const PHASE_PROMOTED = 3;
    public const PHASE_ABORTED = 4;
    public const DECISION_PENDING = 1;
    public const DECISION_PROMOTED = 2;
    public const DECISION_ABORTED = 3;
    public const DECISION_DEADLINE_ABORTED = 4;
    private const DEFAULT_DEADLINE_SECONDS = 300;

    /** TrafficConfig fields in struct order => serde default (REQUIRED when none). */
    private const REQUIRED = "\0required";
    private const FIELDS = [
        'schemaVersion' => self::REQUIRED,
        'generation' => self::REQUIRED,
        'name' => self::REQUIRED,
        'listen' => self::REQUIRED,
        'stable' => self::REQUIRED,
        'candidate' => self::REQUIRED,
        'candidateWeightBasisPoints' => self::REQUIRED,
        'rolloutPhaseCode' => self::PHASE_STABLE,
        'rolloutDeadlineMillis' => null,
        'lastRolloutDecisionCode' => null,
        'lastEvaluatedAtMillis' => null,
        'lastEvaluatedCandidateRequests' => null,
        'lastEvaluatedCandidateErrors' => null,
        'tlsCertificate' => null,
        'tlsPrivateKey' => null,
    ];

    /** TrafficMetrics fields in struct order. */
    public const METRIC_FIELDS = [
        'schemaVersion', 'generation', 'stableRequests', 'stableErrors', 'stableLatencyMicros',
        'candidateRequests', 'candidateErrors', 'candidateLatencyMicros',
    ];

    /** @param list<string> $args */
    public static function run(string $command, array $args, Io $io): int
    {
        return match ($command) {
            'traffic:start' => self::start($args, $io),
            'traffic:set' => self::set($args, $io),
            'traffic:promote' => self::terminal($args, true, $io),
            'traffic:abort' => self::terminal($args, false, $io),
            'traffic:status' => self::status($args, $io),
            'traffic:evaluate' => self::evaluate($args, $io),
            'traffic:stop' => self::stop($args, $io),
        };
    }

    /** traffic_start() */
    private static function start(array $args, Io $io): int
    {
        $name = null;
        $listen = null;
        $stable = null;
        $candidate = null;
        $weight = 0;
        $deadlineSeconds = self::DEFAULT_DEADLINE_SECONDS;
        $certificate = null;
        $privateKey = null;
        $json = false;
        for ($i = 0; $i < count($args); $i++) {
            $argument = $args[$i];
            switch ($argument) {
                case '--listen':
                    $listen = self::socket($args[++$i] ?? null, '--listen');
                    break;
                case '--stable':
                    $stable = self::socket($args[++$i] ?? null, '--stable');
                    break;
                case '--candidate':
                    $candidate = self::socket($args[++$i] ?? null, '--candidate');
                    break;
                case '--weight-bps':
                    $weight = self::basisPoints($args[++$i] ?? null);
                    break;
                case '--deadline-seconds':
                    $deadlineSeconds = self::deadline($args[++$i] ?? null);
                    break;
                case '--tls-cert':
                    $certificate = Validate::requiredUtf8($args[++$i] ?? null, '--tls-cert');
                    break;
                case '--tls-key':
                    $privateKey = Validate::requiredUtf8($args[++$i] ?? null, '--tls-key');
                    break;
                case '--json':
                    $json = true;
                    break;
                default:
                    if (str_starts_with($argument, '-')) {
                        throw new \RuntimeException("unknown traffic:start option: {$argument}");
                    }
                    if ($name !== null) {
                        throw new \RuntimeException('traffic:start accepts one name');
                    }
                    $name = $argument;
            }
        }
        $name ?? throw new \RuntimeException('traffic:start requires a name');
        Validate::name($name);
        $paths = Paths::load();
        $configPath = $paths->trafficConfig($name);
        $statePath = $paths->trafficState($name);
        $metricsPath = $paths->trafficMetrics($name);
        if (file_exists($statePath)) {
            $state = MasterState::tryRead($statePath);
            if ($state !== null && MasterState::isRunning($state)) {
                throw new \RuntimeException('traffic ingress ' . Json::encode($name) . ' is already online');
            }
        }
        $evaluating = $candidate !== null && $weight > 0;
        $config = [
            'schemaVersion' => 1,
            'generation' => 1,
            'name' => $name,
            'listen' => $listen ?? throw new \RuntimeException('traffic:start requires --listen'),
            'stable' => $stable ?? throw new \RuntimeException('traffic:start requires --stable'),
            'candidate' => $candidate,
            'candidateWeightBasisPoints' => $weight,
            'rolloutPhaseCode' => $evaluating ? self::PHASE_EVALUATING : self::PHASE_STABLE,
            'rolloutDeadlineMillis' => $evaluating ? Manager::epochMillis() + $deadlineSeconds * 1000 : null,
            'lastRolloutDecisionCode' => null,
            'lastEvaluatedAtMillis' => null,
            'lastEvaluatedCandidateRequests' => null,
            'lastEvaluatedCandidateErrors' => null,
            'tlsCertificate' => $certificate === null ? null : self::canonical($certificate, 'TLS certificate'),
            'tlsPrivateKey' => $privateKey === null ? null : self::canonical($privateKey, 'TLS private key'),
        ];
        self::validate($config);
        self::write($configPath, $config);
        $stdout = Fs::secureAppendPath("{$paths->logs}/traffic-{$name}.out.log");
        $stderr = Fs::secureAppendPath("{$paths->logs}/traffic-{$name}.error.log");
        try {
            $pid = Proc::spawn([...Executable::self(), '__traffic_proxy', $configPath, $statePath, $metricsPath], null, null, [0 => '/dev/null', 1 => $stdout, 2 => $stderr], true);
        } catch (\RuntimeException $error) {
            throw new \RuntimeException("cannot start traffic ingress: {$error->getMessage()}");
        }
        $deadline = microtime(true) + 10.0;
        while (true) {
            $state = MasterState::tryRead($statePath);
            if ($state !== null && MasterState::isRunning($state)) {
                break;
            }
            // The ingress is detached: reap it only when it already failed.
            $exited = Proc::wait($pid) !== null;
            if ($exited || microtime(true) >= $deadline) {
                throw new \RuntimeException('traffic ingress ' . Json::encode($name) . ' did not become ready');
            }
            usleep(50000);
        }
        self::print($io, $paths, $config, $state, $json);
        return 0;
    }

    /** traffic_set() */
    private static function set(array $args, Io $io): int
    {
        $name = null;
        $candidate = null;
        $weight = null;
        $deadlineSeconds = self::DEFAULT_DEADLINE_SECONDS;
        $json = false;
        for ($i = 0; $i < count($args); $i++) {
            $argument = $args[$i];
            switch ($argument) {
                case '--candidate':
                    $candidate = self::socket($args[++$i] ?? null, '--candidate');
                    break;
                case '--weight-bps':
                    $weight = self::basisPoints($args[++$i] ?? null);
                    break;
                case '--deadline-seconds':
                    $deadlineSeconds = self::deadline($args[++$i] ?? null);
                    break;
                case '--json':
                    $json = true;
                    break;
                default:
                    if (str_starts_with($argument, '-')) {
                        throw new \RuntimeException("unknown traffic:set option: {$argument}");
                    }
                    if ($name !== null) {
                        throw new \RuntimeException('traffic:set accepts one name');
                    }
                    $name = $argument;
            }
        }
        $name ?? throw new \RuntimeException('traffic:set requires a name');
        Validate::name($name);
        $paths = Paths::load();
        $config = self::read($paths->trafficConfig($name));
        if ($candidate !== null) {
            $config['candidate'] = $candidate;
        }
        if ($weight !== null) {
            $config['candidateWeightBasisPoints'] = $weight;
        }
        if ($config['candidate'] !== null && $config['candidateWeightBasisPoints'] > 0) {
            $config['rolloutPhaseCode'] = self::PHASE_EVALUATING;
            $config['rolloutDeadlineMillis'] = Manager::epochMillis() + $deadlineSeconds * 1000;
            $config['lastRolloutDecisionCode'] = null;
            $config['lastEvaluatedAtMillis'] = null;
            $config['lastEvaluatedCandidateRequests'] = null;
            $config['lastEvaluatedCandidateErrors'] = null;
        }
        $config['generation'] = self::nextGeneration($config['generation']);
        self::validate($config);
        self::write($paths->trafficConfig($name), $config);
        self::print($io, $paths, $config, MasterState::tryRead($paths->trafficState($name)), $json);
        return 0;
    }

    /** update_traffic_terminal(): traffic:promote / traffic:abort. */
    private static function terminal(array $args, bool $promote, Io $io): int
    {
        [$name, $json] = Manager::parseNameJson($args, $promote ? 'traffic:promote' : 'traffic:abort');
        $paths = Paths::load();
        $config = self::read($paths->trafficConfig($name));
        if ($promote) {
            $config['stable'] = $config['candidate'] ?? throw new \RuntimeException('traffic ingress has no candidate to promote');
        }
        $config['candidate'] = null;
        $config['candidateWeightBasisPoints'] = 0;
        $config['rolloutPhaseCode'] = $promote ? self::PHASE_PROMOTED : self::PHASE_ABORTED;
        $config['rolloutDeadlineMillis'] = null;
        $config['lastRolloutDecisionCode'] = $promote ? self::DECISION_PROMOTED : self::DECISION_ABORTED;
        $config['generation'] = self::nextGeneration($config['generation']);
        self::write($paths->trafficConfig($name), $config);
        self::print($io, $paths, $config, MasterState::tryRead($paths->trafficState($name)), $json);
        return 0;
    }

    /** traffic_status(): exit 1 while the ingress is not online. */
    private static function status(array $args, Io $io): int
    {
        [$name, $json] = Manager::parseNameJson($args, 'traffic:status');
        $paths = Paths::load();
        $config = self::read($paths->trafficConfig($name));
        $state = MasterState::tryRead($paths->trafficState($name));
        self::print($io, $paths, $config, $state, $json);
        return $state !== null && MasterState::isRunning($state) ? 0 : 1;
    }

    /** traffic_evaluate(): decides a rollout from live evidence; exit 1 while pending. */
    private static function evaluate(array $args, Io $io): int
    {
        $name = null;
        $minimumRequests = null;
        $maximumErrorBasisPoints = null;
        $json = false;
        for ($i = 0; $i < count($args); $i++) {
            $argument = $args[$i];
            switch ($argument) {
                case '--min-candidate-requests':
                    $minimumRequests = Validate::requiredPositive($args[++$i] ?? null, '--min-candidate-requests');
                    break;
                case '--max-candidate-error-bps':
                    $maximumErrorBasisPoints = self::basisPoints($args[++$i] ?? null);
                    break;
                case '--json':
                    $json = true;
                    break;
                default:
                    if (str_starts_with($argument, '-')) {
                        throw new \RuntimeException("unknown traffic:evaluate option: {$argument}");
                    }
                    if ($name !== null) {
                        throw new \RuntimeException('traffic:evaluate accepts one name');
                    }
                    $name = $argument;
            }
        }
        $name ?? throw new \RuntimeException('traffic:evaluate requires a name');
        Validate::name($name);
        $minimumRequests ?? throw new \RuntimeException('traffic:evaluate requires --min-candidate-requests');
        $maximumErrorBasisPoints ?? throw new \RuntimeException('traffic:evaluate requires --max-candidate-error-bps');
        $paths = Paths::load();
        $configPath = $paths->trafficConfig($name);
        $config = self::read($configPath);
        if ($config['candidate'] === null || $config['rolloutPhaseCode'] !== self::PHASE_EVALUATING) {
            throw new \RuntimeException('traffic ingress has no rollout under evaluation');
        }
        $metrics = self::readMetrics($paths->trafficMetrics($name));
        if ($metrics['generation'] !== $config['generation']) {
            throw new \RuntimeException('rollout metrics have not reached the active generation');
        }
        $now = Manager::epochMillis();
        $expired = $config['rolloutDeadlineMillis'] !== null && $now >= $config['rolloutDeadlineMillis'];
        $requests = $metrics['candidateRequests'];
        $errors = $metrics['candidateErrors'];
        // (errors * 10000).div_ceil(requests) as u16
        $errorBasisPoints = $requests === 0 ? 0 : (int) self::divCeil($errors, $requests) & 0xFFFF;
        $decision = match (true) {
            $expired => self::DECISION_DEADLINE_ABORTED,
            $requests < $minimumRequests => self::DECISION_PENDING,
            $errorBasisPoints <= $maximumErrorBasisPoints => self::DECISION_PROMOTED,
            default => self::DECISION_ABORTED,
        };
        $config['lastRolloutDecisionCode'] = $decision;
        $config['lastEvaluatedAtMillis'] = Manager::epochMillis();
        $config['lastEvaluatedCandidateRequests'] = $requests;
        $config['lastEvaluatedCandidateErrors'] = $errors;
        if ($decision !== self::DECISION_PENDING) {
            if ($decision === self::DECISION_PROMOTED) {
                $config['stable'] = $config['candidate'];
                $config['rolloutPhaseCode'] = self::PHASE_PROMOTED;
            } else {
                $config['rolloutPhaseCode'] = self::PHASE_ABORTED;
            }
            $config['candidate'] = null;
            $config['candidateWeightBasisPoints'] = 0;
            $config['rolloutDeadlineMillis'] = null;
            $config['generation'] = self::nextGeneration($config['generation']);
        }
        self::write($configPath, $config);
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode(Json::sorted([
                'schemaVersion' => 1,
                'name' => $name,
                'decisionCode' => $decision,
                'candidateRequests' => $requests,
                'candidateErrors' => $errors,
                'candidateErrorBasisPoints' => $errorBasisPoints,
                'generation' => $config['generation'],
            ])));
        } else {
            $out->line("Rollout {$name}: decision {$decision}");
        }
        return $decision === self::DECISION_PENDING ? 1 : 0;
    }

    /** traffic_stop(): SIGTERM to a verified ingress, then wait up to 20 s. */
    private static function stop(array $args, Io $io): int
    {
        [$name, $json] = Manager::parseNameJson($args, 'traffic:stop');
        $paths = Paths::load();
        $state = MasterState::tryRead($paths->trafficState($name));
        if ($state !== null && MasterState::isRunning($state)) {
            MasterState::signal($state, MasterState::STOP_SIGNAL);
            $deadline = microtime(true) + 20.0;
            while (MasterState::isRunning($state) && microtime(true) < $deadline) {
                usleep(50000);
            }
            if (MasterState::isRunning($state)) {
                throw new \RuntimeException('traffic ingress ' . Json::encode($name) . ' did not stop');
            }
        }
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode(['name' => $name, 'schemaVersion' => 1, 'stateCode' => Records::STATE_STOPPED]));
        } else {
            $out->line("Stopped traffic ingress {$name}");
        }
        return 0;
    }

    /** print_traffic() */
    private static function print(Io $io, Paths $paths, array $config, ?array $state, bool $json): void
    {
        $online = $state !== null && MasterState::isRunning($state);
        $out = Term::stdout($io);
        if (!$json) {
            $candidate = $config['candidate'] === null ? 'None' : "Some({$config['candidate']})";
            $out->line("{$config['name']} " . ($online ? 'online' : 'stopped') . ": {$config['listen']} -> stable {$config['stable']}, candidate {$candidate} @ {$config['candidateWeightBasisPoints']} bps");
            return;
        }
        try {
            $metrics = self::readMetrics($paths->trafficMetrics($config['name']));
        } catch (\RuntimeException) {
            $metrics = null;
        }
        $out->line(Json::encode(Json::sorted([
            'schemaVersion' => 1,
            'name' => $config['name'],
            'stateCode' => $online ? Records::STATE_ONLINE : Records::STATE_STOPPED,
            'pid' => $state['pid'] ?? null,
            'listen' => $config['listen'],
            'stable' => $config['stable'],
            'candidate' => $config['candidate'],
            'candidateWeightBasisPoints' => $config['candidateWeightBasisPoints'],
            'generation' => $config['generation'],
            'rolloutPhaseCode' => $config['rolloutPhaseCode'],
            'rolloutDeadlineMillis' => $config['rolloutDeadlineMillis'],
            'lastRolloutDecisionCode' => $config['lastRolloutDecisionCode'],
            'lastEvaluatedAtMillis' => $config['lastEvaluatedAtMillis'],
            'lastEvaluatedCandidateRequests' => $config['lastEvaluatedCandidateRequests'],
            'lastEvaluatedCandidateErrors' => $config['lastEvaluatedCandidateErrors'],
            'tlsEnabled' => $config['tlsCertificate'] !== null,
            'metrics' => $metrics,
        ])));
    }

    // ---- contracts (src/traffic.rs) ---------------------------------------------

    /** read_config(): a regular file of at most 64 KiB, unknown fields rejected. */
    public static function read(string $path): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            throw new \RuntimeException("cannot read traffic config {$path}: " . Records::osError());
        }
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > self::MAX_CONFIG_BYTES) {
            throw new \RuntimeException("invalid traffic config {$path}");
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new \RuntimeException(Fs::lastError("cannot read traffic config {$path}"));
        }
        try {
            $decoded = Json::decode($bytes);
        } catch (\JsonException $error) {
            throw new \RuntimeException("invalid traffic config: {$error->getMessage()}");
        }
        if (!is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
            throw new \RuntimeException('invalid traffic config: invalid type, expected struct TrafficConfig');
        }
        foreach (array_keys($decoded) as $field) {
            if (!array_key_exists($field, self::FIELDS)) {
                throw new \RuntimeException("invalid traffic config: unknown field `{$field}`");
            }
        }
        $config = [];
        foreach (self::FIELDS as $field => $default) {
            if (array_key_exists($field, $decoded)) {
                $config[$field] = $decoded[$field];
            } elseif ($default === self::REQUIRED && $field !== 'candidate') {
                throw new \RuntimeException("invalid traffic config: missing field `{$field}`");
            } else {
                $config[$field] = $default === self::REQUIRED ? null : $default;
            }
        }
        $u8 = static fn (mixed $value): bool => is_int($value) && $value >= 0 && $value <= 255;
        $u64 = static fn (mixed $value): bool => is_int($value) && $value >= 0;
        $address = static function (mixed $value): ?string {
            $parsed = is_string($value) ? Validate::socketAddress($value) : null;
            return $parsed === null ? null : Validate::formatAddress($parsed);
        };
        $valid = $u8($config['schemaVersion']) && $u64($config['generation']) && is_string($config['name'])
            && is_int($config['candidateWeightBasisPoints']) && $config['candidateWeightBasisPoints'] >= 0 && $config['candidateWeightBasisPoints'] <= 65535
            && $u8($config['rolloutPhaseCode'])
            && ($config['rolloutDeadlineMillis'] === null || $u64($config['rolloutDeadlineMillis']))
            && ($config['lastRolloutDecisionCode'] === null || $u8($config['lastRolloutDecisionCode']))
            && ($config['lastEvaluatedAtMillis'] === null || $u64($config['lastEvaluatedAtMillis']))
            && ($config['lastEvaluatedCandidateRequests'] === null || $u64($config['lastEvaluatedCandidateRequests']))
            && ($config['lastEvaluatedCandidateErrors'] === null || $u64($config['lastEvaluatedCandidateErrors']))
            && ($config['tlsCertificate'] === null || is_string($config['tlsCertificate']))
            && ($config['tlsPrivateKey'] === null || is_string($config['tlsPrivateKey']));
        if (!$valid) {
            throw new \RuntimeException('invalid traffic config: invalid type');
        }
        foreach (['listen', 'stable', 'candidate'] as $field) {
            if ($field === 'candidate' && $config[$field] === null) {
                continue;
            }
            $config[$field] = $address($config[$field]) ?? throw new \RuntimeException('invalid traffic config: invalid socket address syntax');
        }
        return $config;
    }

    /** validate_config() */
    public static function validate(array $config): void
    {
        if ($config['schemaVersion'] !== 1 || $config['generation'] === 0) {
            throw new \RuntimeException('unsupported traffic config contract');
        }
        if ($config['candidateWeightBasisPoints'] > 10000) {
            throw new \RuntimeException('candidate weight must be 0-10000 basis points');
        }
        $decision = $config['lastRolloutDecisionCode'];
        if ($config['rolloutPhaseCode'] < 1 || $config['rolloutPhaseCode'] > 4 || ($decision !== null && ($decision < 1 || $decision > 4))) {
            throw new \RuntimeException('unsupported traffic rollout state');
        }
        if ($config['candidate'] === null && $config['candidateWeightBasisPoints'] !== 0) {
            throw new \RuntimeException('candidate weight requires a candidate upstream');
        }
        if (self::sameAddress($config['listen'], $config['stable']) || ($config['candidate'] !== null && self::sameAddress($config['candidate'], $config['listen']))) {
            throw new \RuntimeException('traffic ingress cannot proxy to its own listener');
        }
        $certificate = $config['tlsCertificate'];
        $privateKey = $config['tlsPrivateKey'];
        if ($certificate !== null && $privateKey !== null) {
            self::validateTlsFile($certificate, 'certificate');
            self::validateTlsFile($privateKey, 'private key');
            if ($certificate === $privateKey) {
                throw new \RuntimeException('traffic TLS certificate and private key must be different files');
            }
        } elseif ($certificate !== null || $privateKey !== null) {
            throw new \RuntimeException('traffic TLS requires both certificate and private key');
        }
        $listen = Validate::socketAddress($config['listen']);
        $unspecified = static function (string $address): bool {
            $ip = Validate::socketAddress($address)[0];
            return $ip === '0.0.0.0' || inet_pton($ip) === inet_pton('::');
        };
        if (!Validate::isLoopback($listen[0])
            && ($unspecified($config['stable']) || ($config['candidate'] !== null && $unspecified($config['candidate'])))) {
            throw new \RuntimeException('public traffic ingress requires explicit upstream addresses');
        }
    }

    /** read_metrics() */
    public static function readMetrics(string $path): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            throw new \RuntimeException(Records::osError());
        }
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > self::MAX_CONFIG_BYTES) {
            throw new \RuntimeException('invalid traffic metrics file');
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new \RuntimeException(Records::osError());
        }
        try {
            $decoded = Json::decode($bytes);
        } catch (\JsonException $error) {
            throw new \RuntimeException($error->getMessage());
        }
        $metrics = [];
        foreach (self::METRIC_FIELDS as $field) {
            $value = is_array($decoded) ? ($decoded[$field] ?? ($field === 'generation' ? 0 : null)) : null;
            if ($value === null) {
                throw new \RuntimeException("missing field `{$field}`");
            }
            if (!is_int($value) || $value < 0 || ($field === 'schemaVersion' && $value > 255)) {
                throw new \RuntimeException("invalid type for `{$field}`");
            }
            $metrics[$field] = $value;
        }
        return $metrics;
    }

    /** write_private_json() of a config, in struct order. */
    public static function write(string $path, array $config): void
    {
        $ordered = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $ordered[$field] = $config[$field];
        }
        Fs::writePrivateJson($path, $ordered);
    }

    private static function validateTlsFile(string $path, string $label): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            throw new \RuntimeException("cannot inspect traffic TLS {$label} {$path}: " . Records::osError());
        }
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] === 0 || $stat['size'] > self::MAX_TLS_FILE_BYTES) {
            throw new \RuntimeException("traffic TLS {$label} must be a non-empty regular file up to 4 MiB");
        }
    }

    private static function sameAddress(string $left, string $right): bool
    {
        return Validate::socketAddress($left) === Validate::socketAddress($right);
    }

    /** fs::canonicalize() of a TLS file. */
    private static function canonical(string $path, string $label): string
    {
        $resolved = $path === '' ? false : @realpath($path);
        if ($resolved === false) {
            $reason = $path !== '' && file_exists($path) ? 'Permission denied (os error 13)' : 'No such file or directory (os error 2)';
            throw new \RuntimeException("cannot resolve {$label} {$path}: {$reason}");
        }
        return $resolved;
    }

    private static function nextGeneration(int $generation): int
    {
        if ($generation >= PHP_INT_MAX) {
            throw new \RuntimeException('traffic generation exhausted');
        }
        return $generation + 1;
    }

    /** (errors * 10000).div_ceil(requests) without overflowing. */
    private static function divCeil(int $errors, int $requests): int|float
    {
        if ($errors <= intdiv(PHP_INT_MAX, 10000)) {
            return intdiv($errors * 10000 + $requests - 1, $requests);
        }
        return ceil($errors * 10000.0 / $requests);
    }

    /** parse_socket(): the canonical "IP:port" text. */
    private static function socket(?string $value, string $option): string
    {
        $parsed = Validate::socketAddress(Validate::requiredUtf8($value, $option))
            ?? throw new \RuntimeException("{$option} requires IP:port");
        return Validate::formatAddress($parsed);
    }

    /** parse_basis_points() */
    private static function basisPoints(?string $value): int
    {
        $parsed = Validate::parseUnsigned(Validate::requiredUtf8($value, '--weight-bps'));
        if ($parsed === null || $parsed > 10000) {
            throw new \RuntimeException('--weight-bps requires an integer from 0 to 10000');
        }
        return $parsed;
    }

    /** parse_rollout_deadline() */
    private static function deadline(?string $value): int
    {
        $parsed = Validate::parseUnsigned(Validate::requiredUtf8($value, '--deadline-seconds'));
        if ($parsed === null || $parsed < 1 || $parsed > 604800) {
            throw new \RuntimeException('--deadline-seconds requires an integer from 1 to 604800');
        }
        return $parsed;
    }
}
