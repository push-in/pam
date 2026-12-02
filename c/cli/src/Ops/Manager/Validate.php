<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

/** Argument and policy validation of src/process_manager.rs (messages verbatim). Throws \RuntimeException. */
final class Validate
{
    public static function name(string $name): void
    {
        if ($name === '' || strlen($name) > 64 || !preg_match('/^[A-Za-z0-9._-]+$/', $name) || $name === '.' || $name === '..') {
            throw new \RuntimeException("application name must contain 1-64 ASCII letters, digits, '.', '-' or '_'");
        }
    }

    /** required_utf8(). */
    public static function requiredUtf8(?string $value, string $option): string
    {
        if ($value === null) {
            throw new \RuntimeException("{$option} requires a value");
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new \RuntimeException("{$option} requires UTF-8");
        }
        return $value;
    }

    /** Rust `str::parse::<u64>()`: digits only, optional leading '+'. */
    public static function parseUnsigned(string $value): ?int
    {
        if (!preg_match('/^\+?[0-9]+$/', $value)) {
            return null;
        }
        $digits = ltrim(ltrim($value, '+'), '0');
        if ($digits === '') {
            return 0;
        }
        if (strlen($digits) > 19 || (strlen($digits) === 19 && strcmp($digits, (string) PHP_INT_MAX) > 0)) {
            return null;
        }
        return (int) $digits;
    }

    public static function requiredPositive(?string $value, string $option): int
    {
        $parsed = self::parseUnsigned(self::requiredUtf8($value, $option));
        if ($parsed === null || $parsed === 0) {
            throw new \RuntimeException("{$option} requires a positive integer");
        }
        return $parsed;
    }

    public static function requiredU64(?string $value, string $option): int
    {
        $parsed = self::parseUnsigned(self::requiredUtf8($value, $option));
        if ($parsed === null) {
            throw new \RuntimeException("{$option} requires a non-negative integer");
        }
        return $parsed;
    }

    public static function resourcePolicy(?int $memoryWarning, ?int $taskWarning, ?int $memoryMax, ?int $taskMax, string $label): void
    {
        if ($memoryWarning === 0 || $taskWarning === 0 || $memoryMax === 0 || $taskMax === 0) {
            throw new \RuntimeException("{$label} resource thresholds must be positive");
        }
        if (($memoryWarning !== null && $memoryMax !== null && $memoryWarning > $memoryMax)
            || ($taskWarning !== null && $taskMax !== null && $taskWarning > $taskMax)) {
            throw new \RuntimeException("{$label} warning cannot exceed its hard limit");
        }
    }

    public static function shutdownPolicy(int $timeoutMillis): void
    {
        if ($timeoutMillis < Records::MIN_SHUTDOWN_TIMEOUT_MILLIS || $timeoutMillis > Records::MAX_SHUTDOWN_TIMEOUT_MILLIS) {
            throw new \RuntimeException('shutdown timeout must be between ' . Records::MIN_SHUTDOWN_TIMEOUT_MILLIS . ' and ' . Records::MAX_SHUTDOWN_TIMEOUT_MILLIS . ' milliseconds');
        }
    }

    public static function healthStartPeriod(int $startPeriodMillis, bool $configured): void
    {
        if ($startPeriodMillis > Records::MAX_HEALTH_START_PERIOD_MILLIS) {
            throw new \RuntimeException('health check start period must be 0-' . Records::MAX_HEALTH_START_PERIOD_MILLIS . ' milliseconds');
        }
        if ($startPeriodMillis > 0 && !$configured) {
            throw new \RuntimeException('health check start period requires a health check URL');
        }
    }

    public static function recoveryPolicy(int $delay, int $maximumDelay, int $maximumRestarts, int $minimumUptime): void
    {
        if ($delay < 10 || $delay > 60000) {
            throw new \RuntimeException('restart delay must be 10-60000 milliseconds');
        }
        if ($maximumDelay < $delay || $maximumDelay > 300000) {
            throw new \RuntimeException('restart backoff maximum must be at least the delay and at most 300000 milliseconds');
        }
        if ($maximumRestarts < 1 || $maximumRestarts > 100) {
            throw new \RuntimeException('maximum unstable restarts must be 1-100');
        }
        if ($minimumUptime < 1000 || $minimumUptime > 3600000) {
            throw new \RuntimeException('minimum stable uptime must be 1000-3600000 milliseconds');
        }
    }

    /**
     * validate_health_policy(): returns [address, path] for a URL, or null.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function healthPolicy(?string $url, int $intervalMillis, int $timeoutMillis, int $failureThreshold): ?array
    {
        if ($intervalMillis < 250 || $intervalMillis > 3600000) {
            throw new \RuntimeException('health check interval must be 250-3600000 milliseconds');
        }
        if ($timeoutMillis < 50 || $timeoutMillis > 5000 || $timeoutMillis >= $intervalMillis) {
            throw new \RuntimeException('health check timeout must be 50-5000 milliseconds and less than the interval');
        }
        if ($failureThreshold < 1 || $failureThreshold > 100) {
            throw new \RuntimeException('health check failure threshold must be 1-100');
        }
        return $url === null ? null : self::healthCheckUrl($url);
    }

    /** parse_health_check_url(). @return array{0: string, 1: string} */
    public static function healthCheckUrl(string $value): array
    {
        if (!str_starts_with($value, 'http://')) {
            throw new \RuntimeException('health check URL must use http://');
        }
        $remainder = substr($value, 7);
        $slash = strpos($remainder, '/');
        [$authority, $path] = $slash === false ? [$remainder, '/'] : [substr($remainder, 0, $slash), substr($remainder, $slash)];
        $address = self::socketAddress($authority);
        if ($address === null) {
            throw new \RuntimeException('health check URL requires an explicit IP address and port');
        }
        if (!self::isLoopback($address[0])) {
            throw new \RuntimeException('health check URL must target a loopback address');
        }
        $lower = strtolower($path);
        if (strlen($path) > 1024 || !str_starts_with($path, '/') || strpbrk($path, "\0\r\n ") !== false
            || str_contains($lower, '%0d') || str_contains($lower, '%0a')) {
            throw new \RuntimeException('health check path is invalid or exceeds 1024 bytes');
        }
        return [self::formatAddress($address), $path];
    }

    /**
     * Rust SocketAddr::from_str: "a.b.c.d:port" or "[v6]:port". Returns [ip, port, isV6] or null.
     *
     * @return array{0: string, 1: int, 2: bool}|null
     */
    public static function socketAddress(string $value): ?array
    {
        if (preg_match('/^\[([0-9A-Fa-f:.]+)\]:([0-9]{1,5})$/', $value, $match)) {
            $ip = $match[1];
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }
            $v6 = true;
        } elseif (preg_match('/^([0-9.]+):([0-9]{1,5})$/', $value, $match)) {
            $ip = $match[1];
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || preg_match('/(^|\.)0[0-9]/', $ip)) {
                return null;
            }
            $v6 = false;
        } else {
            return null;
        }
        $port = (int) $match[2];
        if ($port > 65535) {
            return null;
        }
        return [$v6 ? strtolower(inet_ntop(inet_pton($ip))) : $ip, $port, $v6];
    }

    public static function formatAddress(array $address): string
    {
        return $address[2] ? "[{$address[0]}]:{$address[1]}" : "{$address[0]}:{$address[1]}";
    }

    public static function isLoopback(string $ip): bool
    {
        if (str_contains($ip, ':')) {
            return inet_pton($ip) === inet_pton('::1');
        }
        return str_starts_with($ip, '127.');
    }
}
