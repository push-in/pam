<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Ops\Fs;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Proc;

/**
 * The weighted release ingress of src/traffic.rs (`pam __traffic_proxy CONFIG
 * STATE METRICS`).
 *
 * The parent accepts connections, reloads the config when a higher generation
 * is published (checked every 200 ms), aggregates the per-generation request
 * counters and publishes them every 500 ms. Each connection is served by a
 * forked child with blocking I/O (HTTP/1.1, keep-alive, upgrades tunnelled,
 * optional TLS termination): the child picks stable or candidate by the
 * sha256 bucket of the pam_affinity cookie (else the peer IP) and the path,
 * forwards the request with X-Forwarded-For/-Proto, tags the response with
 * X-PAM-Release, and reports one datagram per request to the parent.
 * SIGTERM stops accepting, lets in-flight requests finish (30 s at most),
 * writes the last metrics and removes the ready state.
 */
final class TrafficProxy
{
    private const CONFIG_INTERVAL = 0.2;
    private const METRICS_INTERVAL = 0.5;
    private const SHUTDOWN_GRACE = 30.0;
    private const MAX_CONNECTIONS = 256;

    private static bool $running = true;

    private array $config;
    private ?array $configStamp = null;
    private array $counters;
    private ?string $written = null;
    private array $children = [];

    private function __construct(
        private readonly string $configPath,
        private readonly string $statePath,
        private readonly string $metricsPath,
    ) {
    }

    /** traffic::run() @throws \RuntimeException */
    public static function serve(string $configPath, string $statePath, string $metricsPath): int
    {
        return (new self($configPath, $statePath, $metricsPath))->loop();
    }

    private function loop(): int
    {
        $this->config = Traffic::read($this->configPath);
        Traffic::validate($this->config);
        $this->configStamp = self::stamp($this->configPath);
        $listen = $this->config['listen'];
        $tls = $this->tlsOptions();
        $context = stream_context_create(['socket' => ['backlog' => 128]]);
        $server = @stream_socket_server("tcp://{$listen}", $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if ($server === false) {
            throw new \RuntimeException("cannot bind PAM traffic ingress {$listen}: {$errstr} (os error {$errno})");
        }
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new \RuntimeException('cannot create traffic metrics channel');
        }
        [$reports, $reporter] = $pair;
        stream_set_blocking($reports, false);
        $this->reset($this->config['generation']);
        self::$running = true;
        pcntl_async_signals(true);
        $stop = static function (): void {
            self::$running = false;
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
        pcntl_signal(SIGPIPE, SIG_IGN);
        $this->publishReady();
        $this->writeMetrics();
        try {
            $nextConfig = microtime(true) + self::CONFIG_INTERVAL;
            $nextMetrics = microtime(true) + self::METRICS_INTERVAL;
            while (self::$running) {
                $read = [$reports];
                if (count($this->children) < self::MAX_CONNECTIONS) {
                    $read[] = $server;
                }
                $write = $except = null;
                $wait = max(0.0, min($nextConfig, $nextMetrics) - microtime(true));
                $ready = @stream_select($read, $write, $except, (int) $wait, (int) (($wait - floor($wait)) * 1000000));
                if ($ready !== false && $ready > 0) {
                    if (in_array($reports, $read, true)) {
                        $this->drainReports($reports);
                    }
                    if (self::$running && in_array($server, $read, true)) {
                        $client = @stream_socket_accept($server, 0, $peer);
                        if ($client !== false) {
                            $this->fork($client, (string) $peer, $server, $reports, $reporter, $tls);
                        }
                    }
                }
                $this->reap(false);
                $now = microtime(true);
                if ($now >= $nextConfig) {
                    $this->reloadConfig();
                    $nextConfig = $now + self::CONFIG_INTERVAL;
                }
                if ($now >= $nextMetrics) {
                    $this->writeMetrics();
                    $nextMetrics = $now + self::METRICS_INTERVAL;
                }
            }
        } finally {
            fclose($server);
            $this->drain($reports);
            fclose($reporter);
            $this->writeMetrics();
            fclose($reports);
            $state = MasterState::tryRead($this->statePath);
            if ($state !== null && $state['pid'] === getmypid()) {
                @unlink($this->statePath);
            }
        }
        return 0;
    }

    /** RustlsConfig::from_pem_file(): the identity must load before the ingress is ready. */
    private function tlsOptions(): ?array
    {
        $certificate = $this->config['tlsCertificate'];
        $privateKey = $this->config['tlsPrivateKey'];
        if ($certificate === null || $privateKey === null) {
            return null;
        }
        $certificateBytes = @file_get_contents($certificate);
        $keyBytes = @file_get_contents($privateKey);
        if ($certificateBytes === false || $keyBytes === false) {
            throw new \RuntimeException('cannot load traffic TLS identity: ' . Records::osError());
        }
        $x509 = @openssl_x509_read($certificateBytes);
        $key = @openssl_pkey_get_private($keyBytes);
        if ($x509 === false) {
            throw new \RuntimeException('cannot load traffic TLS identity: no certificate found');
        }
        if ($key === false) {
            throw new \RuntimeException('cannot load traffic TLS identity: no private key found');
        }
        if (!openssl_x509_check_private_key($x509, $key)) {
            throw new \RuntimeException('cannot load traffic TLS identity: the private key does not match the certificate');
        }
        while (openssl_error_string() !== false) {
        }
        return [
            'local_cert' => $certificate,
            'local_pk' => $privateKey,
            'verify_peer' => false,
            'verify_peer_name' => false,
            'disable_compression' => true,
            'honor_cipher_order' => true,
            'alpn_protocols' => 'http/1.1',
        ];
    }

    // ---- parent ------------------------------------------------------------------

    private function fork($client, string $peer, $server, $reports, $reporter, ?array $tls): void
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            fwrite(STDERR, "pam: cannot fork a traffic connection handler\n");
            fclose($client);
            return;
        }
        if ($pid > 0) {
            $this->children[$pid] = true;
            fclose($client);
            return;
        }
        // Child: serve this connection only.
        pcntl_signal(SIGTERM, static function (): void {
            self::$running = false;
        });
        pcntl_signal(SIGINT, SIG_IGN);
        fclose($server);
        fclose($reports);
        $connection = new TrafficConnection($client, $peer, $this->config, $this->configStamp, $this->configPath, $reporter, $tls);
        try {
            $connection->serve(static fn (): bool => self::$running);
        } catch (\Throwable $error) {
            fwrite(STDERR, "pam: traffic connection failed: {$error->getMessage()}\n");
        }
        // Leave without the parent's shutdown work (finally blocks do not run on exit()).
        exit(0);
    }

    private function reap(bool $block): void
    {
        while ($this->children !== []) {
            $pid = pcntl_waitpid(-1, $status, $block ? 0 : WNOHANG);
            if ($pid <= 0) {
                return;
            }
            unset($this->children[$pid]);
            Proc::forget($pid);
        }
    }

    /** Graceful stop: in-flight requests finish (30 s at most), idle connections close. */
    private function drain($reports): void
    {
        foreach (array_keys($this->children) as $pid) {
            posix_kill($pid, SIGTERM);
        }
        $deadline = microtime(true) + self::SHUTDOWN_GRACE;
        while ($this->children !== [] && microtime(true) < $deadline) {
            $read = [$reports];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 50000) > 0) {
                $this->drainReports($reports);
            }
            $this->reap(false);
        }
        foreach (array_keys($this->children) as $pid) {
            posix_kill($pid, SIGKILL);
        }
        $this->reap(true);
        $this->drainReports($reports);
    }

    /** One datagram per request: "generation candidate error micros". */
    private function drainReports($reports): void
    {
        while (true) {
            $message = @stream_socket_recvfrom($reports, 128);
            if ($message === false || $message === '') {
                return;
            }
            $fields = explode(' ', $message);
            if (count($fields) !== 4) {
                continue;
            }
            [$generation, $candidate, $error, $micros] = array_map('intval', $fields);
            if ($generation > $this->counters['generation']) {
                $this->reloadConfig();
            }
            if ($generation !== $this->counters['generation']) {
                continue;
            }
            $prefix = $candidate === 1 ? 'candidate' : 'stable';
            $this->counters["{$prefix}Requests"]++;
            if ($error === 1) {
                $this->counters["{$prefix}Errors"]++;
            }
            $this->counters["{$prefix}LatencyMicros"] += $micros;
        }
    }

    /** The config watcher: adopts a valid config with a higher generation and resets the counters. */
    private function reloadConfig(): void
    {
        $stamp = self::stamp($this->configPath);
        if ($stamp === null || $stamp === $this->configStamp) {
            return;
        }
        try {
            $candidate = Traffic::read($this->configPath);
            Traffic::validate($candidate);
        } catch (\RuntimeException) {
            return;
        }
        $this->configStamp = $stamp;
        if ($candidate['generation'] > $this->config['generation']) {
            $this->reset($candidate['generation']);
            $this->config = $candidate;
        }
    }

    private function reset(int $generation): void
    {
        $this->counters = array_fill_keys(Traffic::METRIC_FIELDS, 0);
        $this->counters['schemaVersion'] = 1;
        $this->counters['generation'] = $generation;
    }

    /** write_metrics(): compact JSON, private, renamed into place (only when it changed). */
    private function writeMetrics(): void
    {
        $bytes = Json::encode($this->counters);
        if ($bytes === $this->written && file_exists($this->metricsPath)) {
            return;
        }
        $temporary = Fs::withExtension($this->metricsPath, 'tmp-' . getmypid());
        if (@file_put_contents($temporary, $bytes) === false || !@chmod($temporary, 0600) || !@rename($temporary, $this->metricsPath)) {
            @unlink($temporary);
            return;
        }
        $this->written = $bytes;
    }

    /** ReadyState::publish(): a MasterState for this process. */
    private function publishReady(): void
    {
        $pid = getmypid();
        $stat = Proc::linuxStat($pid);
        $state = [
            'version' => 1,
            'pid' => $pid,
            'processStart' => $stat['start'] ?? null,
            'workers' => 1,
            'adminAddress' => null,
            'startedAtMillis' => Manager::epochMillis(),
            'workerSpawnSpreadMillis' => null,
            'workerStartupP95Millis' => null,
            'workerStartupMaxMillis' => null,
            'workerStartupPhaseP95Millis' => null,
        ];
        $temporary = Fs::withExtension($this->statePath, "tmp-{$pid}");
        if (@file_put_contents($temporary, Json::pretty($state)) === false || !@chmod($temporary, 0600) || !@rename($temporary, $this->statePath)) {
            @unlink($temporary);
            throw new \RuntimeException(Fs::lastError('cannot publish traffic ingress state'));
        }
    }

    /** Identity of the config file (atomic renames change the inode). */
    public static function stamp(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @stat($path);
        return $stat === false ? null : [$stat['ino'], $stat['mtime'], $stat['size'], $stat['ctime']];
    }
}
