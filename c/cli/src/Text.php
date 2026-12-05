<?php

declare(strict_types=1);

namespace Pam\Cli;

/** String helpers shared by the commands. */
final class Text
{
    /** Rust `{:?}` formatting of a string. */
    public static function debug(string $value): string
    {
        $out = '"';
        foreach (mb_str_split($value, 1, 'UTF-8') as $char) {
            $out .= match ($char) {
                '"' => '\\"',
                '\\' => '\\\\',
                "\n" => '\\n',
                "\r" => '\\r',
                "\t" => '\\t',
                "\0" => '\\0',
                default => strlen($char) === 1 && (ord($char) < 0x20 || ord($char) === 0x7f)
                    ? sprintf('\\u{%x}', ord($char))
                    : $char,
            };
        }
        return $out . '"';
    }

    /** Human byte size used across the CLI (B, KiB, MiB, GiB). */
    public static function bytes(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024.0 && $unit < count($units) - 1) {
            $value /= 1024.0;
            $unit++;
        }
        return $unit === 0 ? "{$bytes} B" : sprintf('%.1f %s', $value, $units[$unit]);
    }
}
