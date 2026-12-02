<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

/**
 * JSON with the byte-exact output of Rust's serde_json:
 *
 *  - compact (`to_vec`) and pretty (`to_vec_pretty`, two-space indent) forms;
 *  - `$sort = true` sorts object keys by bytes, as a `serde_json::Value`
 *    (BTreeMap) does; `false` keeps insertion order, as a serialized struct;
 *  - strings escape only `"`, `\` and control characters (lowercase `\u00xx`).
 *
 * Objects are `stdClass` or string-keyed arrays; lists are PHP lists, and an
 * empty PHP array is `[]` (use `new \stdClass()` for `{}`).
 */
final class Json
{
    private const MAX_DEPTH = 128;

    public static function encode(mixed $value, bool $pretty = true, bool $sort = false): string
    {
        $output = '';
        self::write($value, $pretty, $sort, 0, $output);
        return $output;
    }

    /**
     * Decodes keeping objects as `stdClass` (so `{}` and `[]` stay distinct).
     *
     * @throws \JsonException
     */
    public static function decode(string $source): mixed
    {
        return json_decode($source, false, self::MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    public static function string(string $value): string
    {
        $encoded = json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        // serde_json writes DEL raw, as PHP does; nothing else differs.
        return $encoded === false ? '""' : $encoded;
    }

    private static function write(mixed $value, bool $pretty, bool $sort, int $depth, string &$output): void
    {
        if ($value === null) {
            $output .= 'null';
        } elseif (is_bool($value)) {
            $output .= $value ? 'true' : 'false';
        } elseif (is_int($value)) {
            $output .= (string) $value;
        } elseif (is_float($value)) {
            $output .= self::float($value);
        } elseif (is_string($value)) {
            $output .= self::string($value);
        } elseif ($value instanceof \stdClass) {
            self::writeObject(get_object_vars($value), $pretty, $sort, $depth, $output);
        } elseif (is_array($value)) {
            if (array_is_list($value)) {
                self::writeList($value, $pretty, $sort, $depth, $output);
            } else {
                self::writeObject($value, $pretty, $sort, $depth, $output);
            }
        } elseif ($value instanceof \JsonSerializable) {
            self::write($value->jsonSerialize(), $pretty, $sort, $depth, $output);
        } else {
            throw new \InvalidArgumentException('value is not JSON serializable');
        }
    }

    /** @param list<mixed> $items */
    private static function writeList(array $items, bool $pretty, bool $sort, int $depth, string &$output): void
    {
        if ($items === []) {
            $output .= '[]';
            return;
        }
        $output .= '[';
        $first = true;
        foreach ($items as $item) {
            $output .= $first ? '' : ',';
            $first = false;
            if ($pretty) {
                $output .= "\n" . str_repeat('  ', $depth + 1);
            }
            self::write($item, $pretty, $sort, $depth + 1, $output);
        }
        if ($pretty) {
            $output .= "\n" . str_repeat('  ', $depth);
        }
        $output .= ']';
    }

    /** @param array<array-key, mixed> $members */
    private static function writeObject(array $members, bool $pretty, bool $sort, int $depth, string &$output): void
    {
        if ($members === []) {
            $output .= '{}';
            return;
        }
        if ($sort) {
            uksort($members, static fn ($left, $right): int => strcmp((string) $left, (string) $right));
        }
        $output .= '{';
        $first = true;
        foreach ($members as $key => $item) {
            $output .= $first ? '' : ',';
            $first = false;
            if ($pretty) {
                $output .= "\n" . str_repeat('  ', $depth + 1);
            }
            $output .= self::string((string) $key) . ($pretty ? ': ' : ':');
            self::write($item, $pretty, $sort, $depth + 1, $output);
        }
        if ($pretty) {
            $output .= "\n" . str_repeat('  ', $depth);
        }
        $output .= '}';
    }

    /** serde_json (ryu) float text: `1.0`, `0.5`, `1e20`, `1.5e-7`. */
    private static function float(float $value): string
    {
        if (!is_finite($value)) {
            return 'null';
        }
        $text = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
        if ($text === false) {
            return 'null';
        }
        if (str_contains($text, 'e') || str_contains($text, 'E')) {
            [$mantissa, $exponent] = preg_split('/[eE]/', $text);
            if (str_ends_with($mantissa, '.0')) {
                $mantissa = substr($mantissa, 0, -2);
            }
            $text = $mantissa . 'e' . ltrim($exponent, '+');
        }
        return $text;
    }
}
