<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

/** Bounded file primitives (streaming hashes, exclusive writes, lstat checks). */
final class Files
{
    private const CHUNK = 65536;

    /**
     * Streams a SHA-256 of the file; fails once more than $limit bytes were read.
     *
     * @return array{0: string, 1: int} hex digest and size
     */
    public static function sha256(string $path, ?int $limit, string $openError, string $limitError): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw Runtime::fail(sprintf($openError, Runtime::osError($path)));
        }
        try {
            $context = hash_init('sha256');
            $bytes = 0;
            while (!feof($handle)) {
                $chunk = fread($handle, self::CHUNK);
                if ($chunk === false) {
                    throw Runtime::fail(sprintf($openError, 'read error'));
                }
                $bytes += strlen($chunk);
                if ($limit !== null && $bytes > $limit) {
                    throw Runtime::fail($limitError);
                }
                hash_update($context, $chunk);
            }
            return [hash_final($context), $bytes];
        } finally {
            fclose($handle);
        }
    }

    /** lstat() or null when the path does not exist. */
    public static function lstat(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        return $stat === false ? null : $stat;
    }

    public static function isSymlink(array $stat): bool
    {
        return ($stat['mode'] & 0170000) === 0120000;
    }

    public static function isRegular(array $stat): bool
    {
        return ($stat['mode'] & 0170000) === 0100000;
    }

    public static function isDirectory(array $stat): bool
    {
        return ($stat['mode'] & 0170000) === 0040000;
    }

    /** Creates the file exclusively (O_EXCL), writes and syncs it. */
    public static function writeNew(string $path, string $contents, string $createError, string $writeError): void
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw Runtime::fail(sprintf($createError, self::createErrorText($path)));
        }
        $written = fwrite($handle, $contents);
        $synced = $written === strlen($contents) && fflush($handle) && (!function_exists('fsync') || fsync($handle));
        fclose($handle);
        if (!$synced) {
            throw Runtime::fail(sprintf($writeError, 'write error'));
        }
    }

    private static function createErrorText(string $path): string
    {
        if (file_exists($path) || is_link($path)) {
            return 'File exists (os error 17)';
        }
        if (!is_dir(dirname($path))) {
            return 'No such file or directory (os error 2)';
        }
        return 'Permission denied (os error 13)';
    }

    /** Recursively removes a directory tree this process created. */
    public static function removeTree(string $path): void
    {
        $stat = self::lstat($path);
        if ($stat === null) {
            return;
        }
        if (!self::isDirectory($stat)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }

    /** Rust `Path::canonicalize` (realpath that fails on missing paths). */
    public static function canonical(string $path): ?string
    {
        $real = realpath($path);
        return $real === false ? null : $real;
    }

    /** Rust `Path::starts_with` on canonical absolute paths (component-wise). */
    public static function within(string $path, string $root): bool
    {
        if ($root === '/') {
            return str_starts_with($path, '/');
        }
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }
}
