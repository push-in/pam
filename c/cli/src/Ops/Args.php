<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

/** Argument helpers with Rust parsing semantics. */
final class Args
{
    /** Rust `str::parse::<u64>()`/`usize`: optional '+', ASCII digits, no overflow. */
    public static function unsigned(string $value): ?int
    {
        if (preg_match('/^\+?([0-9]+)$/D', $value, $match) !== 1) {
            return null;
        }
        $digits = ltrim($match[1], '0');
        if ($digits === '') {
            return 0;
        }
        if (strlen($digits) > 19 || (strlen($digits) === 19 && strcmp($digits, (string) PHP_INT_MAX) > 0)) {
            return null; // beyond PHP_INT_MAX (u64 values above it are not representable)
        }
        return (int) $digits;
    }

    /** "{path}: {reason} (os error N)" for a path that cannot be opened (Rust io::Error Display). */
    public static function osError(string $path): string
    {
        clearstatcache(true, $path);
        if (@posix_access($path, POSIX_F_OK)) {
            @posix_access($path, POSIX_R_OK);
        }
        $errno = posix_get_last_error();
        if ($errno === 0) {
            $errno = 2;
        }
        return posix_strerror($errno) . " (os error {$errno})";
    }

    /** resolve_script(): an existing regular file, canonicalized. */
    public static function resolveScript(string $script): string
    {
        clearstatcache(true, $script);
        if (!file_exists($script)) {
            throw Errors::scriptUnavailable("cannot open {$script}: " . self::osError($script));
        }
        if (!is_file($script)) {
            throw Errors::notAFile("{$script} is not a file");
        }
        $real = realpath($script);
        if ($real === false) {
            throw Errors::scriptUnavailable("cannot open {$script}: " . self::osError($script));
        }
        return $real;
    }

    /** resolve_target(): any existing path, canonicalized. */
    public static function resolveTarget(string $target): string
    {
        $real = realpath($target);
        if ($real === false) {
            throw Errors::scriptUnavailable("cannot open {$target}: " . self::osError($target));
        }
        return $real;
    }
}
