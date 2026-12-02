<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

/**
 * ControlPlaneDiagnostics of src/control_plane.rs: strict decoding
 * (deny_unknown_fields, integer ranges) and validate(). Returned arrays keep
 * the Rust struct field order, so re-encoding matches serde.
 */
final class ControlPlane
{
    public const MAX_DIAGNOSTIC_WORKERS = 4096;
    private const MAX_BODY_BYTES = 1048576;

    private const U8 = 255;
    private const U32 = 4294967295;
    private const U64 = PHP_INT_MAX;

    private const DIAGNOSTICS_FIELDS = [
        'schemaVersion' => self::U8,
        'surfaceCode' => self::U8,
        'resultCode' => self::U8,
        'generation' => self::U64,
        'desiredWorkers' => self::U64,
        'readyWorkers' => self::U64,
        'workers' => 'workers',
    ];

    private const WORKER_FIELDS = [
        'workerId' => self::U64,
        'generation' => self::U64,
        'pid' => self::U32,
        'pool' => 'string',
        'lifecycleCode' => self::U8,
        'resultCode' => self::U8,
        'currentLagMicros' => self::U64,
        'maxLagMicros' => self::U64,
        'averageLagMicros' => self::U64,
        'lagSampleCount' => self::U64,
    ];

    /** parse_control_plane_diagnostics(). @throws \RuntimeException */
    public static function parseDiagnostics(string $body): array
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new \RuntimeException('control-plane diagnostics exceed the 1 MiB limit');
        }
        try {
            $value = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            $diagnostics = self::decodeStruct($value, self::DIAGNOSTICS_FIELDS, 'struct ControlPlaneDiagnostics');
        } catch (\JsonException $error) {
            throw new \RuntimeException("invalid control-plane diagnostics: {$error->getMessage()}");
        } catch (\UnexpectedValueException $error) {
            throw new \RuntimeException("invalid control-plane diagnostics: {$error->getMessage()}");
        }
        self::validate($diagnostics);
        return $diagnostics;
    }

    /** ControlPlaneDiagnostics::validate(). @throws \RuntimeException */
    public static function validate(array $diagnostics): void
    {
        if ($diagnostics['schemaVersion'] !== 1) {
            throw new \RuntimeException("unsupported control-plane diagnostics schema version {$diagnostics['schemaVersion']}");
        }
        if ($diagnostics['surfaceCode'] !== 1) {
            throw new \RuntimeException("unsupported control-plane diagnostics surface code {$diagnostics['surfaceCode']}");
        }
        if (!in_array($diagnostics['resultCode'], [1, 2], true)) {
            throw new \RuntimeException("unknown diagnostics result code {$diagnostics['resultCode']}");
        }
        if ($diagnostics['desiredWorkers'] > self::MAX_DIAGNOSTIC_WORKERS || count($diagnostics['workers']) > self::MAX_DIAGNOSTIC_WORKERS) {
            throw new \RuntimeException('control-plane diagnostics exceed the ' . self::MAX_DIAGNOSTIC_WORKERS . '-worker limit');
        }
        if ($diagnostics['readyWorkers'] > count($diagnostics['workers'])) {
            throw new \RuntimeException('ready worker count exceeds reported workers');
        }
        $identities = [];
        foreach ($diagnostics['workers'] as $worker) {
            if ($worker['lifecycleCode'] < 1 || $worker['lifecycleCode'] > 4) {
                throw new \RuntimeException("unknown worker lifecycle {$worker['lifecycleCode']}");
            }
            if (!in_array($worker['resultCode'], [1, 2], true)) {
                throw new \RuntimeException("unknown worker result code {$worker['resultCode']}");
            }
            if ($worker['pid'] === 0) {
                throw new \RuntimeException('worker PID must be positive');
            }
            if ($worker['pool'] === '' || strlen($worker['pool']) > 128) {
                throw new \RuntimeException('worker pool names must contain between 1 and 128 bytes');
            }
            if ($worker['lagSampleCount'] === 0 && $worker['averageLagMicros'] !== 0) {
                throw new \RuntimeException('worker lag average requires at least one sample');
            }
            $identity = "{$worker['workerId']}:{$worker['generation']}:{$worker['pid']}";
            if (isset($identities[$identity])) {
                throw new \RuntimeException('control-plane diagnostics contain a duplicate worker identity');
            }
            $identities[$identity] = true;
        }
    }

    /** @throws \UnexpectedValueException with a serde-like message */
    private static function decodeStruct(mixed $value, array $fields, string $expected): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new \UnexpectedValueException('invalid type: ' . self::describe($value) . ", expected {$expected}");
        }
        foreach (array_keys($value) as $key) {
            if (!array_key_exists((string) $key, $fields)) {
                $names = implode(', ', array_map(static fn (string $name): string => "`{$name}`", array_keys($fields)));
                throw new \UnexpectedValueException("unknown field `{$key}`, expected one of {$names}");
            }
        }
        $result = [];
        foreach ($fields as $name => $type) {
            if (!array_key_exists($name, $value)) {
                throw new \UnexpectedValueException("missing field `{$name}`");
            }
            $field = $value[$name];
            if ($type === 'workers') {
                if (!is_array($field) || !array_is_list($field)) {
                    throw new \UnexpectedValueException('invalid type: ' . self::describe($field) . ', expected a sequence');
                }
                $result[$name] = array_map(static fn (mixed $worker): array => self::decodeStruct($worker, self::WORKER_FIELDS, 'struct WorkerDiagnostics'), $field);
            } elseif ($type === 'string') {
                if (!is_string($field)) {
                    throw new \UnexpectedValueException('invalid type: ' . self::describe($field) . ', expected a string');
                }
                $result[$name] = $field;
            } else {
                $bits = match ($type) { self::U8 => 'u8', self::U32 => 'u32', default => 'u64' };
                if (!is_int($field)) {
                    throw new \UnexpectedValueException('invalid type: ' . self::describe($field) . ", expected {$bits}");
                }
                if ($field < 0 || $field > $type) {
                    throw new \UnexpectedValueException("invalid value: integer `{$field}`, expected {$bits}");
                }
                $result[$name] = $field;
            }
        }
        return $result;
    }

    private static function describe(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean `' . ($value ? 'true' : 'false') . '`',
            is_int($value) => ($value < 0 ? 'integer' : 'integer') . " `{$value}`",
            is_float($value) => "floating point `{$value}`",
            is_string($value) => "string \"{$value}\"",
            is_array($value) && ($value === [] || array_is_list($value)) => 'sequence',
            default => 'map',
        };
    }
}
