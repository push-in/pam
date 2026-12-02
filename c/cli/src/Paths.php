<?php

declare(strict_types=1);

namespace Pam\Cli;

/** Filesystem and install-layout helpers. */
final class Paths
{
    /** Absolute path of the running `pam` binary. */
    public static function binary(): string
    {
        $self = @readlink('/proc/self/exe');
        if (is_string($self) && $self !== '') {
            return $self;
        }
        return PHP_BINARY !== '' ? PHP_BINARY : 'pam';
    }

    /** Root of the installation (the directory that holds bin/, lib/, share/). */
    public static function installRoot(): string
    {
        return dirname(self::binary(), 2);
    }

    /** share/pam of the installation (PAM_HOME). */
    public static function pamHome(): string
    {
        $home = getenv('PAM_HOME');
        return is_string($home) && $home !== '' ? $home : self::installRoot() . '/share/pam';
    }

    /** c/cli (installed as share/pam/cli). */
    public static function cliRoot(): string
    {
        return dirname(__DIR__);
    }

    /** Bundled init templates (c/cli/templates). */
    public static function templates(string $relative = ''): string
    {
        $root = self::cliRoot() . '/templates';
        return $relative === '' ? $root : self::join($root, $relative);
    }

    public static function join(string $base, string $relative): string
    {
        if ($relative === '' || $relative === '.') {
            return $base;
        }
        if (str_starts_with($relative, '/')) {
            return $relative;
        }
        return rtrim($base, '/') === '' ? '/' . $relative : rtrim($base, '/') . '/' . $relative;
    }

    /** $path and every parent up to the filesystem root (like Rust Path::ancestors). */
    public static function ancestors(string $path): \Generator
    {
        $path = $path === '/' ? '/' : rtrim($path, '/');
        while (true) {
            yield $path;
            $parent = dirname($path);
            if ($parent === $path || $path === '' || $path === '.') {
                return;
            }
            $path = $parent;
        }
    }

    /** Component-wise prefix test (Rust Path::starts_with). */
    public static function startsWith(string $path, string $prefix): bool
    {
        if ($prefix === '/') {
            return str_starts_with($path, '/');
        }
        $prefix = rtrim($prefix, '/');
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }

    /** Text of the last PHP warning, as `<reason> (os error N)` when it carries an errno. */
    public static function lastError(): string
    {
        $error = error_get_last();
        $message = is_array($error) ? (string) $error['message'] : 'unknown error';
        $colon = strrpos($message, '): ');
        if ($colon !== false) {
            $message = substr($message, $colon + 3);
        }
        $errors = [
            'No such file or directory' => 2,
            'Permission denied' => 13,
            'File exists' => 17,
            'Not a directory' => 20,
            'Is a directory' => 21,
            'Directory not empty' => 39,
        ];
        foreach ($errors as $reason => $code) {
            if (str_contains($message, $reason)) {
                return "{$reason} (os error {$code})";
            }
        }
        return $message;
    }

    /** Creates a directory and its parents. */
    public static function mkdir(string $path, int $mode = 0777): void
    {
        if (is_dir($path)) {
            return;
        }
        if (!@mkdir($path, $mode, true) && !is_dir($path)) {
            throw new Fail("cannot create {$path}: " . self::lastError());
        }
    }

    /** Writes a file, failing with `cannot write <path>: <reason>`. */
    public static function write(string $path, string $contents): void
    {
        if (@file_put_contents($path, $contents) === false) {
            throw new Fail("cannot write {$path}: " . self::lastError());
        }
    }

    /** Writes a new file; refuses to overwrite. */
    public static function writeNew(string $path, string $contents): void
    {
        if (file_exists($path) || is_link($path)) {
            throw new Fail("refusing to overwrite {$path}");
        }
        self::write($path, $contents);
    }

    public static function read(string $path): string
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new Fail("cannot read {$path}: " . self::lastError());
        }
        return $contents;
    }

    /** Recursively removes a file, symlink or directory (symlinks are never followed). */
    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (!@unlink($path)) {
                throw new Fail("cannot remove {$path}: " . self::lastError());
            }
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $entries = @scandir($path);
        if ($entries === false) {
            throw new Fail("cannot read {$path}: " . self::lastError());
        }
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove($path . '/' . $entry);
            }
        }
        if (!@rmdir($path)) {
            throw new Fail("cannot remove {$path}: " . self::lastError());
        }
    }

    /** Copies a directory tree (files and directories; symlinks are copied as links). */
    public static function copyTree(string $source, string $destination): void
    {
        self::mkdir($destination);
        $entries = @scandir($source);
        if ($entries === false) {
            throw new Fail("cannot read {$source}: " . self::lastError());
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $from = $source . '/' . $entry;
            $to = $destination . '/' . $entry;
            if (is_link($from)) {
                @symlink((string) readlink($from), $to);
            } elseif (is_dir($from)) {
                self::copyTree($from, $to);
            } elseif (!@copy($from, $to)) {
                throw new Fail("cannot copy {$from} to {$to}: " . self::lastError());
            } else {
                @chmod($to, fileperms($from) & 0777);
            }
        }
    }
}
