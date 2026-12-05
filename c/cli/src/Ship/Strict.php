<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

use Pam\Cli\Text;

/**
 * Typed decoding of a JSON document (from Json::decode) that mirrors serde's
 * `deny_unknown_fields` structs: unknown or missing fields and wrong types
 * fail with serde's wording (without its line/column suffix).
 *
 * Schema types: 'u8', 'u64', 'string', '?u64', '?string' (Option, may be
 * missing or null), ['object', schema], ['?object', schema], ['list', schema],
 * ['default-list', schema] (missing means []).
 */
final class Strict
{
    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function object(mixed $value, array $schema, string $prefix): array
    {
        if (!$value instanceof \stdClass) {
            throw Runtime::fail($prefix . 'invalid type: ' . self::describe($value) . ', expected a struct');
        }
        $members = get_object_vars($value);
        $expected = implode(', ', array_map(static fn (string $name): string => "`{$name}`", array_keys($schema)));
        foreach ($members as $name => $_) {
            if (!array_key_exists((string) $name, $schema)) {
                throw Runtime::fail($prefix . "unknown field `{$name}`, expected one of {$expected}");
            }
        }
        $result = [];
        foreach ($schema as $name => $type) {
            $present = array_key_exists($name, $members);
            $optional = is_string($type) ? str_starts_with($type, '?') : in_array($type[0], ['?object', 'default-list'], true);
            if (!$present || ($optional && $members[$name] === null && $type !== 'default-list')) {
                if (!$optional) {
                    throw Runtime::fail($prefix . "missing field `{$name}`");
                }
                $result[$name] = is_array($type) && $type[0] === 'default-list' ? [] : null;
                continue;
            }
            $result[$name] = self::value($members[$name], $type, $prefix);
        }
        return $result;
    }

    private static function value(mixed $value, string|array $type, string $prefix): mixed
    {
        if (is_array($type)) {
            [$kind, $schema] = $type;
            if ($kind === 'object' || $kind === '?object') {
                return self::object($value, $schema, $prefix);
            }
            if (!is_array($value)) {
                throw Runtime::fail($prefix . 'invalid type: ' . self::describe($value) . ', expected a sequence');
            }
            return array_map(static fn (mixed $item): array => self::object($item, $schema, $prefix), $value);
        }
        $type = ltrim($type, '?');
        if ($type === 'string') {
            if (!is_string($value)) {
                throw Runtime::fail($prefix . 'invalid type: ' . self::describe($value) . ', expected a string');
            }
            return $value;
        }
        $expected = $type === 'u8' ? 'u8' : 'u64';
        if (!is_int($value)) {
            throw Runtime::fail($prefix . 'invalid type: ' . self::describe($value) . ", expected {$expected}");
        }
        if ($value < 0 || ($type === 'u8' && $value > 255)) {
            throw Runtime::fail($prefix . "invalid value: integer `{$value}`, expected {$expected}");
        }
        return $value;
    }

    /** serde's `Unexpected` description. */
    private static function describe(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean `' . ($value ? 'true' : 'false') . '`',
            is_int($value) => "integer `{$value}`",
            is_float($value) => "floating point `{$value}`",
            is_string($value) => 'string ' . Text::debug($value),
            is_array($value) => 'sequence',
            default => 'map',
        };
    }
}
