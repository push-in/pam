<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Ops\Fs;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Proc;

/**
 * The live manager dashboard of src/process_manager.rs.
 *
 * Config <state>/live-dashboard.json = {schemaVersion, listen, tokenSha256: [32 bytes]};
 * state <state>/runtime/live-dashboard.json = {schemaVersion, stateCode, pid,
 * processStartTicks, listen, startedAtMillis}. The server is a detached
 * `pam __manager_dashboard_server CONFIG STATE` process serving one request at
 * a time on a loopback address (HTTP Basic user `pam` or Bearer token).
 */
final class LiveDashboard
{
    public const MAX_REQUEST_BYTES = 16384;
    public const MAX_DASHBOARD_BYTES = 2097152;

    private static bool $running = true;

    /** read_live_dashboard_state(). @throws \RuntimeException */
    public static function readState(string $path): array
    {
        $state = Fs::readPrivateJson($path);
        $fields = ['schemaVersion', 'stateCode', 'pid', 'processStartTicks', 'listen', 'startedAtMillis'];
        foreach ($fields as $field) {
            if (!is_array($state) || !array_key_exists($field, $state)) {
                throw new \RuntimeException("invalid manager JSON: missing field `{$field}`");
            }
        }
        $listen = is_string($state['listen']) ? Validate::socketAddress($state['listen']) : null;
        foreach (['schemaVersion', 'stateCode', 'pid', 'processStartTicks', 'startedAtMillis'] as $field) {
            if (!is_int($state[$field]) || $state[$field] < 0) {
                throw new \RuntimeException("invalid manager JSON: invalid type for `{$field}`");
            }
        }
        if ($listen === null) {
            throw new \RuntimeException('invalid manager JSON: invalid socket address syntax');
        }
        if ($state['schemaVersion'] !== 1 || $state['stateCode'] !== 1 || !Validate::isLoopback($listen[0]) || $listen[1] === 0
            || $state['pid'] === 0 || $state['processStartTicks'] === 0) {
            throw new \RuntimeException('invalid live dashboard state contract');
        }
        $state['listen'] = Validate::formatAddress($listen);
        return $state;
    }

    public static function tryReadState(string $path): ?array
    {
        try {
            return self::readState($path);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /** live_dashboard_running(): alive, not a zombie, same start ticks. */
    public static function running(array $state): bool
    {
        if ($state['pid'] <= 0 || $state['pid'] > 2147483647 || !posix_kill($state['pid'], 0)) {
            return false;
        }
        $stat = Proc::linuxStat($state['pid']);
        return $stat !== null && $stat['state'] !== 'Z' && $stat['start'] === $state['processStartTicks'];
    }

    /** print_live_dashboard_state() text. */
    public static function describe(array $state, bool $json): string
    {
        if ($json) {
            return Json::encode(Json::sorted([
                'schemaVersion' => 1,
                'stateCode' => 1,
                'online' => true,
                'pid' => $state['pid'],
                'listen' => $state['listen'],
                'startedAtMillis' => $state['startedAtMillis'],
            ]));
        }
        return "Live PAM manager dashboard online at http://{$state['listen']}";
    }

    /** The stopped JSON of dashboard:status/dashboard:stop. */
    public static function stoppedJson(): string
    {
        return Json::encode(['online' => false, 'schemaVersion' => 1, 'stateCode' => 2]);
    }

    /** Reads and validates the server config. @throws \RuntimeException */
    public static function readConfig(string $path): array
    {
        $config = Fs::readPrivateJson($path);
        if (!is_array($config) || !array_key_exists('schemaVersion', $config) || !array_key_exists('listen', $config) || !array_key_exists('tokenSha256', $config)) {
            throw new \RuntimeException('invalid manager JSON: missing field');
        }
        $digest = $config['tokenSha256'];
        if (!is_array($digest) || !array_is_list($digest) || count($digest) !== 32) {
            throw new \RuntimeException('invalid manager JSON: tokenSha256 must hold 32 bytes');
        }
        $bytes = '';
        foreach ($digest as $byte) {
            if (!is_int($byte) || $byte < 0 || $byte > 255) {
                throw new \RuntimeException('invalid manager JSON: tokenSha256 must hold 32 bytes');
            }
            $bytes .= chr($byte);
        }
        $listen = is_string($config['listen']) ? Validate::socketAddress($config['listen']) : null;
        if (!is_int($config['schemaVersion']) || $listen === null) {
            throw new \RuntimeException('invalid manager JSON: invalid live dashboard config');
        }
        if ($config['schemaVersion'] !== 1 || !Validate::isLoopback($listen[0]) || $listen[1] === 0) {
            throw new \RuntimeException('invalid live dashboard config contract');
        }
        return ['listen' => $listen, 'digest' => $bytes];
    }

    /** live_dashboard_server(): serves until SIGTERM/SIGINT, then removes the state file. @throws \RuntimeException */
    public static function serve(string $configPath, string $statePath): int
    {
        $config = self::readConfig($configPath);
        $address = Validate::formatAddress($config['listen']);
        $server = @stream_socket_server("tcp://{$address}", $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException("cannot bind live dashboard {$address}: {$errstr} (os error {$errno})");
        }
        self::$running = true;
        pcntl_async_signals(true);
        $stop = static function (): void {
            self::$running = false;
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
        $pid = getmypid();
        $stat = Proc::linuxStat($pid) ?? throw new \RuntimeException('cannot identify live dashboard process');
        Fs::writePrivateJson($statePath, [
            'schemaVersion' => 1,
            'stateCode' => 1,
            'pid' => $pid,
            'processStartTicks' => $stat['start'],
            'listen' => $address,
            'startedAtMillis' => (int) floor(microtime(true) * 1000),
        ]);
        try {
            while (self::$running) {
                $read = [$server];
                $write = $except = null;
                // Blocks until a client connects; signals interrupt the wait.
                $ready = @stream_select($read, $write, $except, 60);
                if ($ready === false || $ready === 0 || !self::$running) {
                    continue;
                }
                $client = @stream_socket_accept($server, 0);
                if ($client === false) {
                    continue;
                }
                try {
                    self::handle($client, $config['digest']);
                } catch (\RuntimeException $error) {
                    fwrite(STDERR, "live dashboard request rejected: {$error->getMessage()}\n");
                } finally {
                    fclose($client);
                }
            }
        } finally {
            fclose($server);
        }
        if (file_exists($statePath) && !@unlink($statePath)) {
            throw new \RuntimeException(Fs::lastError('cannot remove live dashboard state'));
        }
        return 0;
    }

    /** serve_live_dashboard_request(). @param resource $client */
    private static function handle($client, string $expectedDigest): void
    {
        stream_set_timeout($client, 2);
        $request = '';
        while (!str_contains($request, "\r\n\r\n")) {
            $chunk = fread($client, 2048);
            if ($chunk === false || $chunk === '') {
                if (stream_get_meta_data($client)['timed_out']) {
                    throw new \RuntimeException('Resource temporarily unavailable (os error 11)');
                }
                throw new \RuntimeException('request ended before headers');
            }
            $request .= $chunk;
            if (strlen($request) > self::MAX_REQUEST_BYTES) {
                self::respond($client, '431 Request Header Fields Too Large', 'text/plain; charset=utf-8', "Request headers exceed 16 KiB.\n");
                return;
            }
        }
        if (!mb_check_encoding($request, 'UTF-8')) {
            throw new \RuntimeException('request headers are not UTF-8');
        }
        $lines = explode("\r\n", $request);
        $parts = preg_split('/\s+/', trim(array_shift($lines)), -1, PREG_SPLIT_NO_EMPTY);
        $method = $parts[0] ?? '';
        $target = $parts[1] ?? '';
        if (count($parts) > 3 || ($parts[2] ?? '') !== 'HTTP/1.1') {
            self::respond($client, '400 Bad Request', 'text/plain; charset=utf-8', "Malformed HTTP request.\n");
            return;
        }
        $credential = null;
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false && strcasecmp(substr($line, 0, $colon), 'authorization') === 0) {
                $credential = self::credential(trim(substr($line, $colon + 1)));
                break;
            }
        }
        if ($credential === null || !hash_equals($expectedDigest, hash('sha256', $credential, true))) {
            self::respond($client, '401 Unauthorized', 'text/plain; charset=utf-8',
                "Authentication required. Use HTTP Basic user pam with the dashboard token as password, or a Bearer token.\n",
                ['WWW-Authenticate: Basic realm="PAM manager", charset="UTF-8"']);
            return;
        }
        if ($method !== 'GET') {
            self::respond($client, '405 Method Not Allowed', 'text/plain; charset=utf-8', "Only GET is supported.\n", ['Allow: GET']);
            return;
        }
        if ($target === '/') {
            $html = ManagerDashboard::renderLive(ManagerDashboard::applications(Paths::load()));
            if (strlen($html) > self::MAX_DASHBOARD_BYTES) {
                throw new \RuntimeException('live dashboard exceeds the 2 MiB safety limit');
            }
            self::respond($client, '200 OK', 'text/html; charset=utf-8', $html);
        } elseif ($target === '/health') {
            self::respond($client, '200 OK', 'application/json; charset=utf-8', '{"schemaVersion":1,"stateCode":1,"healthy":true}');
        } else {
            self::respond($client, '404 Not Found', 'text/plain; charset=utf-8', "Not found.\n");
        }
    }

    /** live_dashboard_credential(): "Bearer TOKEN" or "Basic base64(pam:TOKEN)". */
    private static function credential(string $header): ?string
    {
        if (str_starts_with($header, 'Bearer ')) {
            return substr($header, 7);
        }
        if (!str_starts_with($header, 'Basic ')) {
            return null;
        }
        $decoded = base64_decode(substr($header, 6), true);
        if ($decoded === false || !mb_check_encoding($decoded, 'UTF-8') || !str_starts_with($decoded, 'pam:')) {
            return null;
        }
        return substr($decoded, 4);
    }

    /** write_http_response(). @param resource $client */
    private static function respond($client, string $status, string $contentType, string $body, array $extraHeaders = []): void
    {
        $headers = "HTTP/1.1 {$status}\r\nContent-Type: {$contentType}\r\nContent-Length: " . strlen($body)
            . "\r\nConnection: close\r\nCache-Control: no-store\r\nPragma: no-cache\r\nX-Content-Type-Options: nosniff\r\nX-Frame-Options: DENY\r\nReferrer-Policy: no-referrer\r\nContent-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'\r\n";
        foreach ($extraHeaders as $header) {
            $headers .= "{$header}\r\n";
        }
        $payload = "{$headers}\r\n{$body}";
        $written = 0;
        while ($written < strlen($payload)) {
            $count = @fwrite($client, substr($payload, $written, 65536));
            if ($count === false || $count === 0) {
                throw new \RuntimeException('Broken pipe (os error 32)');
            }
            $written += $count;
        }
    }

    /** Rust io::Error text for the last failed PHP filesystem call. */
    public static function osError(): string
    {
        $message = error_get_last()['message'] ?? '';
        foreach ([
            'No such file or directory' => 2, 'Permission denied' => 13, 'File exists' => 17,
            'Not a directory' => 20, 'Is a directory' => 21, 'No space left on device' => 28,
        ] as $text => $code) {
            if (str_contains($message, $text)) {
                return "{$text} (os error {$code})";
            }
        }
        return preg_replace('/^[a-z_]+\([^)]*\): (Failed to open stream: )?/i', '', $message) ?: 'unknown error';
    }
}
