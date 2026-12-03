<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

/**
 * Argument parsing of the release commands of src/process_manager.rs (deploy,
 * deploy:history, rollback, traffic:*), messages verbatim. The commands
 * themselves are not ported yet: valid arguments end in a "not available" error.
 * Throws \RuntimeException.
 */
final class Rollout
{
    private const MAX_DEPLOY_HISTORY = 50;

    /** @param list<string> $args */
    public static function parse(string $command, array $args): void
    {
        match ($command) {
            'deploy' => self::deploy($args),
            'rollback' => self::rollback($args),
            'traffic:start' => self::trafficStart($args),
            'traffic:set' => self::trafficSet($args),
            'traffic:evaluate' => self::trafficEvaluate($args),
            default => self::nameJson($args, $command),
        };
    }

    /** parse_deploy_arguments() */
    private static function deploy(array $args): void
    {
        $values = array_values(array_filter($args, static fn (string $argument): bool => $argument !== '--json'));
        if (count($values) !== 2) {
            throw new \RuntimeException('deploy requires NAME RELEASE_DIRECTORY and optional --json');
        }
        Validate::name(Validate::requiredUtf8($values[0], 'deploy name'));
    }

    /** parse_rollback_arguments() */
    private static function rollback(array $args): void
    {
        $name = null;
        $steps = 1;
        for ($i = 0; $i < count($args); $i++) {
            $argument = $args[$i];
            if ($argument === '--steps') {
                $steps = Validate::requiredPositive($args[++$i] ?? null, '--steps');
            } elseif ($argument === '--json') {
                continue;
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
