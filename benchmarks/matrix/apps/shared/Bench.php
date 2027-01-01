<?php

declare(strict_types=1);

namespace PamBench;

/**
 * What every app's routes compute, so that frameworks differ only in routing,
 * request and response handling. Rules of the TechEmpower FrameworkBenchmarks
 * tests (https://github.com/TechEmpower/FrameworkBenchmarks/wiki/Project-Information-Framework-Tests-Overview).
 */
final class Bench
{
    public const string PLAINTEXT = 'Hello, World!';

    private static ?\PDO $pdo = null;
    private static ?\PDOStatement $world = null;
    private static ?\PDOStatement $fortunes = null;

    /** One connection per worker (persistent under PHP-FPM, where a worker is a request). */
    public static function pdo(): \PDO
    {
        return self::$pdo ??= new \PDO(
            (string) getenv('BENCH_DSN') ?: 'pgsql:host=127.0.0.1;port=15432;dbname=bench',
            (string) (getenv('BENCH_DB_USER') ?: 'bench'),
            null,
            [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_PERSISTENT => PHP_SAPI === 'fpm-fcgi',
            ],
        );
    }

    /** @return array{id: int, randomNumber: int} */
    public static function randomWorld(): array
    {
        self::$world ??= self::pdo()->prepare('SELECT id, randomnumber FROM world WHERE id = ?');
        self::$world->execute([random_int(1, 10_000)]);
        $row = self::$world->fetch();
        return ['id' => (int) $row['id'], 'randomNumber' => (int) $row['randomnumber']];
    }

    /** `queries` clamped to 1..500, as the test's rules say. @return list<array{id: int, randomNumber: int}> */
    public static function worlds(mixed $queries): array
    {
        $count = min(500, max(1, (int) (is_numeric($queries) ? $queries : 1)));
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = self::randomWorld();
        }
        return $rows;
    }

    /** The fortunes, plus one added at request time, sorted by message. @return list<array{id: int, message: string}> */
    public static function fortunes(): array
    {
        self::$fortunes ??= self::pdo()->prepare('SELECT id, message FROM fortune');
        self::$fortunes->execute();
        $rows = [];
        foreach (self::$fortunes->fetchAll() as $row) {
            $rows[] = ['id' => (int) $row['id'], 'message' => (string) $row['message']];
        }
        $rows[] = ['id' => 0, 'message' => 'Additional fortune added at request time.'];
        usort($rows, static fn (array $a, array $b): int => strcmp($a['message'], $b['message']));
        return $rows;
    }

    /** The fortunes page; every framework renders this same template. @param list<array{id: int, message: string}> $rows */
    public static function fortunesHtml(array $rows): string
    {
        ob_start();
        require __DIR__ . '/fortunes.phtml';
        return (string) ob_get_clean();
    }

    /** The session cookie of the apps that have no session layer of their own. */
    public const string SESSION_COOKIE = 'BENCHSESSID';

    /** A cookie's value from a Cookie header, for apps whose request object does not parse them. */
    public static function cookie(string $header, string $name): ?string
    {
        foreach (explode(';', $header) as $pair) {
            [$key, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($key === $name) {
                return $value;
            }
        }
        return null;
    }

    /**
     * `/session` without a framework session: PHP's own session (files),
     * the id from the request's cookie, the cookie set by the caller (a PSR-7
     * response carries it; PHP's header() would not reach it on every server).
     * Reads and writes one key, like a login check.
     *
     * @return array{visits: int, id: string, new: bool}
     */
    public static function visit(?string $id): array
    {
        $new = $id === null || preg_match('/^[a-zA-Z0-9,-]{22,128}$/', $id) !== 1;
        $directory = sys_get_temp_dir() . '/pam-matrix-sessions';
        if (!is_dir($directory)) {
            @mkdir($directory, 0700, true);
        }
        session_id($new ? session_create_id() : $id);
        session_start(['use_cookies' => false, 'cache_limiter' => '', 'save_path' => $directory]);
        $visits = (int) ($_SESSION['visits'] ?? 0) + 1;
        $_SESSION['visits'] = $visits;
        $sid = (string) session_id();
        session_write_close();
        return ['visits' => $visits, 'id' => $sid, 'new' => $new];
    }

    /** What `/_runtime` reports: the settings the gate compares, read in this worker. @return array<string, mixed> */
    public static function runtime(): array
    {
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        return [
            'php' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'opcache.enable' => (string) ini_get('opcache.enable'),
            'opcache.jit' => (string) ini_get('opcache.jit'),
            'opcache.jit_buffer_size' => (string) ini_get('opcache.jit_buffer_size'),
            'opcache.validate_timestamps' => (string) ini_get('opcache.validate_timestamps'),
            'opcache_enabled' => is_array($status) && ($status['opcache_enabled'] ?? false) === true,
            'jit_on' => is_array($status) && ($status['jit']['on'] ?? false) === true,
            // grows while the JIT still compiles traces: the cost windows wait for it
            'jit_buffer_free' => is_array($status) ? ($status['jit']['buffer_free'] ?? null) : null,
            'memory_limit' => (string) ini_get('memory_limit'),
            'extensions' => count(get_loaded_extensions()),
        ];
    }
}
