<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

/** Private state files, as src/process_manager.rs writes them (0700 dirs, 0600 files, atomic rename). */
final class Fs
{
    public const MAX_RECORD_BYTES = 1048576;

    /** secure_directory(): create, refuse symlinks, chmod 0700. */
    public static function secureDirectory(string $path): void
    {
        self::ensureDirectory($path, 'refusing symlink manager directory');
        if (!@chmod($path, 0700)) {
            throw new \RuntimeException(self::lastError("cannot secure {$path}"));
        }
    }

    /** ensure_directory(): create, refuse symlinks. */
    public static function ensureDirectory(string $path, string $symlinkMessage = 'refusing symlink directory'): void
    {
        if (!is_dir($path) && !@mkdir($path, 0777, true) && !is_dir($path)) {
            throw new \RuntimeException(self::lastError("cannot create {$path}"));
        }
        if (is_link($path)) {
            throw new \RuntimeException("{$symlinkMessage} {$path}");
        }
    }

    /** Rust Path::with_extension(): replaces the last extension of the file name. */
    public static function withExtension(string $path, string $extension): string
    {
        $directory = dirname($path);
        $name = basename($path);
        $dot = strrpos($name, '.');
        if ($dot !== false && $dot > 0) {
            $name = substr($name, 0, $dot);
        }
        $name .= $extension === '' ? '' : ".{$extension}";
        return $directory === '.' && !str_starts_with($path, './') ? $name : "{$directory}/{$name}";
    }

    /** write_private_bytes(): temp file 0600 (create_new), fsync, rename. */
    public static function writePrivate(string $path, string $bytes): void
    {
        if (is_link($path)) {
            throw new \RuntimeException("refusing symlink file {$path}");
        }
        $temporary = self::withExtension($path, 'tmp-' . getmypid());
        $previous = umask(0077);
        try {
            $file = @fopen($temporary, 'x');
        } finally {
            umask($previous);
        }
        if ($file === false) {
            throw new \RuntimeException(self::lastError('cannot create manager record'));
        }
        try {
            if (@fwrite($file, $bytes) !== strlen($bytes) || !fflush($file) || !@fsync($file)) {
                throw new \RuntimeException(self::lastError('cannot write manager record'));
            }
        } finally {
            fclose($file);
        }
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException(self::lastError('cannot publish manager record'));
        }
    }

    /** write_private_json(): pretty JSON, at most 1 MiB. */
    public static function writePrivateJson(string $path, mixed $value): void
    {
        $bytes = Json::pretty($value);
        if (strlen($bytes) > self::MAX_RECORD_BYTES) {
            throw new \RuntimeException('manager JSON exceeds 1 MiB');
        }
        self::writePrivate($path, $bytes);
    }

    /** read_private_json(): a regular file of at most 1 MiB, decoded to arrays. */
    public static function readPrivateJson(string $path): mixed
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            // lstat() fails for a missing entry, or for a directory that cannot be searched.
            $reason = is_dir(dirname($path)) && !is_executable(dirname($path))
                ? 'Permission denied (os error 13)'
                : 'No such file or directory (os error 2)';
            throw new \RuntimeException("cannot read {$path}: {$reason}");
        }
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > self::MAX_RECORD_BYTES) {
            throw new \RuntimeException("invalid manager file {$path}");
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new \RuntimeException(self::lastError("cannot read {$path}"));
        }
        try {
            return Json::decode($bytes);
        } catch (\JsonException $error) {
            throw new \RuntimeException("invalid manager JSON: {$error->getMessage()}");
        }
    }

    /** secure_append(): refuses symlinks; creates the log 0600. Returns the path (spawn opens it). */
    public static function secureAppendPath(string $path): string
    {
        if (is_link($path)) {
            throw new \RuntimeException("refusing symlink log {$path}");
        }
        $previous = umask(0077);
        try {
            $file = @fopen($path, 'a');
        } finally {
            umask($previous);
        }
        if ($file === false) {
            throw new \RuntimeException(self::lastError("cannot open log {$path}"));
        }
        fclose($file);
        return $path;
    }

    /** Message of the last PHP warning, Rust io::Error style ("prefix: reason"). */
    public static function lastError(string $prefix): string
    {
        $error = error_get_last();
        $reason = $error['message'] ?? 'unknown error';
        $reason = preg_replace('/^[a-z_]+\([^)]*\): /i', '', $reason);
        return "{$prefix}: {$reason}";
    }
}
