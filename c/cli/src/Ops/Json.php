<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

/**
 * serde_json-compatible encoding.
 *
 * - Structs serialize in declaration order: build arrays in that order.
 * - `json!({...})` values are BTreeMaps (no preserve_order feature): pass them
 *   through sorted() so keys come out alphabetically, as Rust printed them.
 * - An empty map must be `new \stdClass()` (an empty PHP array is `[]`).
 */
final class Json
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** serde_json::to_string / Value Display. */
    public static function encode(mixed $value): string
    {
        return json_encode($value, self::FLAGS);
    }

    /** serde_json::to_string_pretty (two-space indentation). */
    public static function pretty(mixed $value): string
    {
        $json = json_encode($value, self::FLAGS | JSON_PRETTY_PRINT);
        return preg_replace_callback('/^(?: {4})+/m', static fn (array $m): string => substr($m[0], 0, intdiv(strlen($m[0]), 2)), $json);
    }

    /** Recursively sorts map keys (serde_json::Value object order). Lists keep their order. */
    public static function sorted(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
            if ($value === []) {
                return new \stdClass();
            }
        }
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::sorted(...), $value);
        }
        ksort($value, SORT_STRING);
        return array_map(self::sorted(...), $value);
    }

    /**
     * Decodes a JSON object/array into PHP arrays.
     *
     * @throws \JsonException
     */
    public static function decode(string $json): mixed
    {
        return json_decode($json, true, 128, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }
}
