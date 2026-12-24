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

    /**
     * ancestors() for a project or Composer lookup: stops before the first
     * directory another user could have written, so a pam.json, composer.json
     * or vendor/ planted in /tmp, /var/tmp or a shared checkout never becomes
     * the project of a command run below it (the rule of the Composer preload,
     * trusted_by_owner() in c/src/owner_trust.h; git's safe.directory). A
     * missing directory is passed over: it holds nothing to read. When the
     * walk stops at a directory that, or one above it, holds a project file,
     * stderr says why (warnOnce()).
     *
     * @return \Generator<int, string>
     */
    public static function trustedAncestors(string $path): \Generator
    {
        return self::untilUntrusted(self::ancestors($path));
    }

    /**
     * The directories of a lookup walk, up to the first one trustedAncestors()
     * stops at.
     *
     * @param iterable<string> $walk
     * @return \Generator<int, string>
     */
    public static function untilUntrusted(iterable $walk): \Generator
    {
        foreach ($walk as $directory) {
            $reason = self::untrustedBecause($directory);
            if ($reason !== null) {
                self::reportStoppedWalk($directory, $reason);
                return;
            }
            yield $directory;
        }
    }

    /**
     * Why another user could have written the directory $path (owned by
     * someone other than us or root, writable by others, or by a group not
     * ours), or null. Group write of our own group is fine: with the user
     * private groups of Debian and Ubuntu (umask 002) every project directory
     * has it. A path listed in PAM_TRUSTED_DIRS (trustedDirListed()) is
     * trusted whatever its owner and mode.
     */
    public static function untrustedBecause(string $path): ?string
    {
        if (!function_exists('posix_geteuid')) {
            return null;
        }
        $info = @stat($path === '' ? '/' : $path);
        if ($info === false) {
            return null;
        }
        $reason = null;
        if ($info['uid'] !== posix_geteuid() && $info['uid'] !== 0) {
            $reason = "is owned by uid {$info['uid']}, not by you or root";
        } elseif (($info['mode'] & 0o002) !== 0) {
            $reason = 'is writable by other users';
        } elseif (($info['mode'] & 0o020) !== 0 && $info['gid'] !== posix_getegid()) {
            $reason = "is writable by group {$info['gid']}, not yours";
        }
        return $reason !== null && self::trustedDirListed($path) ? null : $reason;
    }

    /**
     * Whether $path is, or is below, a directory listed in PAM_TRUSTED_DIRS:
     * absolute paths separated by ':', compared by their physical path
     * (realpath), or `*` for every path, as git's safe.directory=*. Relative,
     * empty and missing entries are ignored. Read from the environment of the
     * process only, never from a file of the project, so whoever runs pam
     * decides it (pamc_trusted_dir_listed() in c/src/owner_trust.h, ADR 0048).
     */
    public static function trustedDirListed(string $path): bool
    {
        $list = getenv('PAM_TRUSTED_DIRS');
        if (!is_string($list) || $list === '') {
            return false;
        }
        $physical = null;
        foreach (explode(':', $list) as $entry) {
            if ($entry === '*') {
                return true;
            }
            if (!str_starts_with($entry, '/')) {
                continue;
            }
            $physical ??= realpath($path === '' ? '/' : $path);
            if ($physical === false) {
                return false;
            }
            $listed = realpath($entry);
            if ($listed !== false && ($physical === $listed || $listed === '/' || str_starts_with($physical, "{$listed}/"))) {
                return true;
            }
        }
        return false;
    }

    /** One line on stderr, for a warning that must not end the command. */
    public static function warn(string $line): void
    {
        $stream = defined('STDERR') ? STDERR : fopen('php://stderr', 'wb');
        if ($stream !== false) {
            fwrite($stream, $line);
        }
    }

    /**
     * warn() for a line this process, or the pam that started it (`pam doctor`
     * runs `pam doctor --ci`), has not printed yet: printed lines are kept in
     * the environment children inherit.
     */
    public static function warnOnce(string $line): void
    {
        $key = substr(hash('sha256', $line), 0, 16);
        $printed = getenv('PAM_WARNED_LINES');
        $printed = is_string($printed) ? $printed : '';
        if (in_array($key, explode(' ', $printed), true)) {
            return;
        }
        putenv('PAM_WARNED_LINES=' . ltrim("{$printed} {$key}"));
        self::warn($line);
    }


    private static function reportStoppedWalk(string $directory, string $reason): void
    {
        foreach (self::ancestors($directory) as $candidate) {
            foreach (['pam.json', 'pam-native.json', 'artisan', 'composer.json'] as $marker) {
                if (is_file(self::join($candidate, $marker))) {
                    self::warnOnce(sprintf(
                        "pam: ignoring %s: the project lookup stops at %s, which %s (fix the owner or permissions, or add it to PAM_TRUSTED_DIRS)\n",
                        self::join($candidate, $marker),
                        $directory === '' ? '/' : $directory,
                        $reason,
                    ));
                    return;
                }
            }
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
