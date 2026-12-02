<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

/** src/admin_auth.rs: the control-plane bearer token from PAM_ADMIN_TOKEN or PAM_ADMIN_TOKEN_FILE. */
final class AdminAuth
{
    public const TOKEN_ENV = 'PAM_ADMIN_TOKEN';
    public const TOKEN_FILE_ENV = 'PAM_ADMIN_TOKEN_FILE';
    private const MIN_TOKEN_BYTES = 32;
    private const MAX_TOKEN_BYTES = 256;

    /** load(): the token, or null when neither variable is set. @throws \RuntimeException */
    public static function load(): ?string
    {
        $direct = getenv(self::TOKEN_ENV);
        $file = getenv(self::TOKEN_FILE_ENV);
        if ($direct !== false && $file !== false) {
            throw new \RuntimeException('set only one of ' . self::TOKEN_ENV . ' or ' . self::TOKEN_FILE_ENV);
        }
        if ($direct !== false) {
            return self::validate($direct);
        }
        if ($file !== false) {
            return self::readFile($file);
        }
        return null;
    }

    /** read_file(): a regular, non-symlink file of at most 258 bytes, one trailing newline allowed. */
    public static function readFile(string $path): string
    {
        $env = self::TOKEN_FILE_ENV;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            throw new \RuntimeException("cannot inspect {$env} {$path}: " . self::osError());
        }
        if (($stat['mode'] & 0170000) !== 0100000) {
            throw new \RuntimeException("{$env} must reference a regular non-symlink file");
        }
        $limit = self::MAX_TOKEN_BYTES + 2;
        if ($stat['size'] > $limit) {
            throw new \RuntimeException("{$env} exceeds the {$limit}-byte limit");
        }
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            throw new \RuntimeException("cannot open {$env} {$path}: " . self::osError());
        }
        try {
            $opened = fstat($handle);
            if ($opened === false || ($opened['mode'] & 0170000) !== 0100000 || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']) {
                throw new \RuntimeException("{$env} changed while it was being opened");
            }
            $bytes = (string) stream_get_contents($handle, $limit + 1);
        } finally {
            fclose($handle);
        }
        if (strlen($bytes) > $limit) {
            throw new \RuntimeException("{$env} exceeds the {$limit}-byte limit");
        }
        if (str_ends_with($bytes, "\r\n")) {
            $bytes = substr($bytes, 0, -2);
        } elseif (str_ends_with($bytes, "\n")) {
            $bytes = substr($bytes, 0, -1);
        }
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            throw new \RuntimeException("{$env} must contain valid ASCII");
        }
        return self::validate($bytes);
    }

    /** validate(): 32-256 printable, non-whitespace ASCII bytes. */
    public static function validate(string $token): string
    {
        $length = strlen($token);
        if ($length < self::MIN_TOKEN_BYTES || $length > self::MAX_TOKEN_BYTES || preg_match('/^[\x21-\x7e]+$/', $token) !== 1) {
            throw new \RuntimeException('admin token must contain ' . self::MIN_TOKEN_BYTES . ' to ' . self::MAX_TOKEN_BYTES . ' non-whitespace ASCII characters');
        }
        return $token;
    }

    private static function osError(): string
    {
        $message = error_get_last()['message'] ?? '';
        if (str_contains($message, 'No such file')) {
            return 'No such file or directory (os error 2)';
        }
        if (str_contains($message, 'Permission denied')) {
            return 'Permission denied (os error 13)';
        }
        return preg_replace('/^[a-z_]+\([^)]*\): (Failed to open stream: )?/i', '', $message);
    }
}
