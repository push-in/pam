<?php

declare(strict_types=1);

namespace Pam\Cli;

/**
 * JSON helpers that reproduce serde_json output byte for byte.
 *
 * - pretty(): `serde_json::to_string_pretty` (2-space indent, unescaped
 *   slashes and Unicode, `1.0` for whole floats).
 * - sorted(): object keys in byte order, as `serde_json::json!` / parsed
 *   `Value`s are stored in a BTreeMap. Use it for every value that the Rust
 *   CLI built with json! or parsed into a Value; leave struct-shaped values
 *   (declaration order) unsorted.
 * - Empty objects must be passed as `new \stdClass()` (or Json::object()).
 */
final class Json
{
    public const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public static function pretty(mixed $value): string
    {
        $json = json_encode($value, self::FLAGS | JSON_PRETTY_PRINT);
        // PHP indents with 4 spaces, serde with 2; indentation is the only
        // leading whitespace because strings never contain raw newlines.
        return (string) preg_replace_callback(
            '/^( {4})+/m',
            static fn (array $match): string => str_repeat(' ', intdiv(strlen($match[0]), 2)),
            $json,
        );
    }

    public static function compact(mixed $value): string
    {
        return json_encode($value, self::FLAGS);
    }

    /** Recursively sorts object keys (lists keep their order). */
    public static function sorted(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
            if ($value === []) {
                return new \stdClass();
            }
            ksort($value, SORT_STRING);
            return array_map(self::sorted(...), $value);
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

    /** Decodes JSON into arrays, keeping `{}` as stdClass so it re-encodes as an object. */
    public static function decode(string $json, string $what = 'JSON'): mixed
    {
        try {
            return self::objects(json_decode($json, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING));
        } catch (\JsonException $error) {
            throw new Fail("invalid {$what}: {$error->getMessage()}");
        }
    }

    public static function object(): \stdClass
    {
        return new \stdClass();
    }

    private static function objects(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $array = get_object_vars($value);
            if ($array === []) {
                return new \stdClass();
            }
            return array_map(self::objects(...), $array);
        }
        if (is_array($value)) {
            return array_map(self::objects(...), $value);
        }
        return $value;
    }
}
