<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Io;
use Pam\Cli\Ops\Fs;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Term;

/**
 * The release commands of src/process_manager.rs: deploy, deploy:history and
 * rollback (readiness-gated activation with a bounded history under
 * <state>/deployments/<name>.json). traffic:* only check their arguments here.
 * Throws \RuntimeException.
 */
final class Rollout
{
    private const MAX_DEPLOY_HISTORY = 50;
    private const EVENT_BASELINE = 1;
    private const EVENT_DEPLOY = 2;
    private const EVENT_ROLLBACK = 3;
    private const ACTION_ACTIVATED = 1;
    private const ACTION_ROLLED_BACK = 2;
    private const ACTION_UNCHANGED = 3;

    /** @param list<string> $args */
    public static function run(string $command, array $args, Io $io): int
    {
        return match ($command) {
            'deploy' => self::deploy($args, $io),
            'deploy:history' => self::history($args, $io),
            'rollback' => self::rollback($args, $io),
            default => self::unported($command, $args),
        };
    }

    private static function unported(string $command, array $args): int
    {
        match ($command) {
            'traffic:start' => self::trafficStart($args),
            'traffic:set' => self::trafficSet($args),
            'traffic:evaluate' => self::trafficEvaluate($args),
            default => self::nameJson($args, $command),
        };
        throw new \RuntimeException("`{$command}` is not available in the C core yet");
    }

    /** deploy() */
    private static function deploy(array $args, Io $io): int
    {
        [$name, $release, $json] = self::parseDeploy($args);
        $release = self::releaseDirectory($release);
        $paths = Paths::load();
        $record = Records::read($paths->application($name));
        if ($record['workingDirectory'] === $release) {
            self::printResult($io, $name, $release, self::ACTION_UNCHANGED, $json);
            return 0;
        }
        $history = self::readHistory($paths, $name);
        if ($history['entries'] === []) {
            $history['entries'][] = self::entry($record['workingDirectory'], $record['createdAtMillis'], self::EVENT_BASELINE);
        }
        self::activate($paths, $record, $release);
        self::append($history, self::entry($release, Manager::epochMillis(), self::EVENT_DEPLOY));
        Fs::writePrivateJson($paths->deployment($name), $history);
        self::printResult($io, $name, $release, self::ACTION_ACTIVATED, $json);
        return 0;
    }

    /** rollback() */
    private static function rollback(array $args, Io $io): int
    {
        [$name, $steps, $json] = self::parseRollback($args);
        $paths = Paths::load();
        $record = Records::read($paths->application($name));
        $history = self::readHistory($paths, $name);
        $candidates = [];
        foreach (array_reverse($history['entries']) as $entry) {
            if ($entry['releaseDirectory'] !== $record['workingDirectory']) {
                $candidates[] = $entry['releaseDirectory'];
            }
        }
        $target = $candidates[$steps - 1]
            ?? throw new \RuntimeException('application ' . Json::encode($name) . " has no rollback target for {$steps} step(s)");
        $target = self::releaseDirectory($target);
        self::activate($paths, $record, $target);
        self::append($history, self::entry($target, Manager::epochMillis(), self::EVENT_ROLLBACK));
        Fs::writePrivateJson($paths->deployment($name), $history);
        self::printResult($io, $name, $target, self::ACTION_ROLLED_BACK, $json);
        return 0;
    }

    /** deployment_history() */
    private static function history(array $args, Io $io): int
    {
        [$name, $json] = Manager::parseNameJson($args, 'deploy:history');
        $history = self::readHistory(Paths::load(), $name);
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode($history));
        } elseif ($history['entries'] === []) {
            $out->line("No deployment history for {$name}.");
        } else {
            $out->line("RELEASE\tEVENT\tACTIVATED_AT_MS");
            foreach ($history['entries'] as $entry) {
                $out->line("{$entry['releaseDirectory']}\t{$entry['eventKindCode']}\t{$entry['activatedAtMillis']}");
            }
        }
        return 0;
    }

    /**
     * activate_release(): stop the current master, point the record at the
     * release, restart and wait for readiness; on failure restore the previous
     * record and restart it.
     */
    private static function activate(Paths $paths, array $previous, string $release): void
    {
        $state = Records::runningState($previous);
        if ($state !== null) {
            Manager::terminateMaster($state, $previous['shutdownTimeoutMillis']);
        }
        $candidate = $previous;
        $candidate['workingDirectory'] = $release;
        if ($candidate['kindCode'] === Records::KIND_LARAVEL_OCTANE) {
            $candidate['masterStateFile'] = "{$release}/.pam/octane.json";
        }
        $recordPath = $paths->application($candidate['name']);
        Records::write($recordPath, $candidate);
        try {
            Manager::restartRecord($candidate, false, false, null);
        } catch (\RuntimeException $error) {
            Records::write($recordPath, $previous);
            try {
                Manager::restartRecord($previous, false, false, null);
            } catch (\RuntimeException $recovery) {
                throw new \RuntimeException("release failed ({$error->getMessage()}); previous release recovery also failed ({$recovery->getMessage()})");
            }
            throw new \RuntimeException("release failed readiness and previous release was restored: {$error->getMessage()}");
        }
    }

    /** read_deployment_history() */
    private static function readHistory(Paths $paths, string $name): array
    {
        Validate::name($name);
        $path = $paths->deployment($name);
        if (!file_exists($path) && !is_link($path)) {
            return ['schemaVersion' => 1, 'name' => $name, 'entries' => []];
        }
        $history = Fs::readPrivateJson($path);
        foreach (['schemaVersion', 'name', 'entries'] as $field) {
            if (!is_array($history) || !array_key_exists($field, $history)) {
                throw new \RuntimeException("invalid manager JSON: missing field `{$field}`");
            }
        }
        if (!is_int($history['schemaVersion']) || !is_string($history['name']) || !is_array($history['entries']) || !array_is_list($history['entries'])) {
            throw new \RuntimeException('invalid manager JSON: invalid deployment history');
        }
        $entries = [];
        foreach ($history['entries'] as $entry) {
            foreach (['releaseDirectory', 'activatedAtMillis', 'eventKindCode'] as $field) {
                if (!is_array($entry) || !array_key_exists($field, $entry)) {
                    throw new \RuntimeException("invalid manager JSON: missing field `{$field}`");
                }
            }
            if (!is_string($entry['releaseDirectory']) || !is_int($entry['activatedAtMillis']) || $entry['activatedAtMillis'] < 0
                || !is_int($entry['eventKindCode']) || $entry['eventKindCode'] < 0 || $entry['eventKindCode'] > 255) {
                throw new \RuntimeException('invalid manager JSON: invalid deployment entry');
            }
            $entries[] = self::entry($entry['releaseDirectory'], $entry['activatedAtMillis'], $entry['eventKindCode']);
        }
        if ($history['schemaVersion'] !== 1 || $history['name'] !== $name || count($entries) > self::MAX_DEPLOY_HISTORY) {
            throw new \RuntimeException('invalid deployment history contract');
        }
        foreach ($entries as $entry) {
            if ($entry['eventKindCode'] < 1 || $entry['eventKindCode'] > 3) {
                throw new \RuntimeException('invalid deployment event kind');
            }
        }
        return ['schemaVersion' => 1, 'name' => $name, 'entries' => $entries];
    }

    /** DeploymentEntry, in struct order. */
    private static function entry(string $release, int $activatedAtMillis, int $eventKind): array
    {
        return ['releaseDirectory' => $release, 'activatedAtMillis' => $activatedAtMillis, 'eventKindCode' => $eventKind];
    }

    /** append_deployment_entry(): keeps the newest MAX_DEPLOY_HISTORY entries. */
    private static function append(array &$history, array $entry): void
    {
        $history['entries'][] = $entry;
        if (count($history['entries']) > self::MAX_DEPLOY_HISTORY) {
            $history['entries'] = array_slice($history['entries'], -self::MAX_DEPLOY_HISTORY);
        }
    }

    /** validate_release_directory(): no symlink, canonical, a directory. */
    private static function releaseDirectory(string $path): string
    {
        clearstatcache();
        if (is_link($path)) {
            throw new \RuntimeException("refusing symlink release directory {$path}");
        }
        $resolved = $path === '' ? false : @realpath($path);
        if ($resolved === false) {
            $reason = $path !== '' && file_exists($path) ? 'Permission denied (os error 13)' : 'No such file or directory (os error 2)';
            throw new \RuntimeException("cannot resolve release directory: {$reason}");
        }
        if (!is_dir($resolved)) {
            throw new \RuntimeException('release target must be a directory');
        }
        return $resolved;
    }

    /** print_deployment_result() */
    private static function printResult(Io $io, string $name, string $release, int $action, bool $json): void
    {
        $out = Term::stdout($io);
        if ($json) {
            $out->line(Json::encode(Json::sorted(['schemaVersion' => 1, 'name' => $name, 'actionCode' => $action, 'releaseDirectory' => $release])));
            return;
        }
        $verb = match ($action) {
            self::ACTION_ACTIVATED => 'Deployed',
            self::ACTION_ROLLED_BACK => 'Rolled back',
            default => 'Unchanged',
        };
        $out->line("{$verb} {$name} -> {$release}");
    }

    /**
     * parse_deploy_arguments()
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private static function parseDeploy(array $args): array
    {
        $values = array_values(array_filter($args, static fn (string $argument): bool => $argument !== '--json'));
        if (count($values) !== 2) {
            throw new \RuntimeException('deploy requires NAME RELEASE_DIRECTORY and optional --json');
        }
        $name = Validate::requiredUtf8($values[0], 'deploy name');
        Validate::name($name);
        return [$name, $values[1], in_array('--json', $args, true)];
    }

    /**
     * parse_rollback_arguments()
     *
     * @return array{0: string, 1: int, 2: bool}
     */
    private static function parseRollback(array $args): array
    {
        $name = null;
        $steps = 1;
        $json = false;
        for ($i = 0; $i < count($args); $i++) {
            $argument = $args[$i];
            if ($argument === '--steps') {
                $steps = Validate::requiredPositive($args[++$i] ?? null, '--steps');
            } elseif ($argument === '--json') {
                $json = true;
            } elseif (str_starts_with($argument, '-')) {
                throw new \RuntimeException("unknown rollback option: {$argument}");
            } elseif ($name === null) {
                $name = $argument;
            } else {
                throw new \RuntimeException('rollback accepts one application name');
            }
        }
        Validate::name($name ?? throw new \RuntimeException('rollback requires an application name'));
        if ($steps > self::MAX_DEPLOY_HISTORY) {
            throw new \RuntimeException('--steps cannot exceed ' . self::MAX_DEPLOY_HISTORY);
        }
        return [$name, $steps, $json];
    }

    /** parse_name_json() */
    private static function nameJson(array $args, string $command): void
    {
        $name = null;
        foreach ($args as $argument) {
            if ($argument === '--json') {
                continue;
            }
            if (str_starts_with($argument, '-') || $name !== null) {
                throw new \RuntimeException("{$command} requires one application name and optional --json");
            }
            $name = $argument;
        }
        Validate::name($name ?? throw new \RuntimeException("{$command} requires an application name"));
    }

    /** The option loop of traffic_start() */
    private static function trafficStart(array $args): void
    {
        $name = null;
        $listen = null;
        $stable = null;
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
                    self::socket($args[++$i] ?? null, '--candidate');
                    break;
                case '--weight-bps':
                    self::basisPoints($args[++$i] ?? null);
                    break;
                case '--deadline-seconds':
                    self::deadline($args[++$i] ?? null);
                    break;
                case '--tls-cert':
                case '--tls-key':
                    Validate::requiredUtf8($args[++$i] ?? null, $argument);
                    break;
                case '--json':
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
        Validate::name($name ?? throw new \RuntimeException('traffic:start requires a name'));
        $listen ?? throw new \RuntimeException('traffic:start requires --listen');
        $stable ?? throw new \RuntimeException('traffic:start requires --stable');
    }

    /** The option loop of traffic_set() */
    private static function trafficSet(array $args): void
    {
        $name = null;
        for ($i = 0; $i < count($args); $i++) {
            $argument = $args[$i];
            switch ($argument) {
                case '--candidate':
                    self::socket($args[++$i] ?? null, '--candidate');
                    break;
                case '--weight-bps':
                    self::basisPoints($args[++$i] ?? null);
                    break;
                case '--deadline-seconds':
                    self::deadline($args[++$i] ?? null);
                    break;
                case '--json':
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
        Validate::name($name ?? throw new \RuntimeException('traffic:set requires a name'));
    }

    /** The option loop of traffic_evaluate() */
    private static function trafficEvaluate(array $args): void
    {
        $name = null;
        $minimum = null;
        $maximum = null;
        for ($i = 0; $i < count($args); $i++) {
            $argument = $args[$i];
            switch ($argument) {
                case '--min-candidate-requests':
                    $minimum = Validate::requiredPositive($args[++$i] ?? null, '--min-candidate-requests');
                    break;
                case '--max-candidate-error-bps':
                    $maximum = self::basisPoints($args[++$i] ?? null);
                    break;
                case '--json':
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
        Validate::name($name ?? throw new \RuntimeException('traffic:evaluate requires a name'));
        $minimum ?? throw new \RuntimeException('traffic:evaluate requires --min-candidate-requests');
        $maximum ?? throw new \RuntimeException('traffic:evaluate requires --max-candidate-error-bps');
    }

    /** parse_socket() */
    private static function socket(?string $value, string $option): array
    {
        return Validate::socketAddress(Validate::requiredUtf8($value, $option))
            ?? throw new \RuntimeException("{$option} requires IP:port");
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
