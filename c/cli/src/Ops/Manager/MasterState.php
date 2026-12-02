<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Proc;

/**
 * The `pam start --state-file` contract (src/cluster.rs MasterState, version 1):
 * {version, pid, processStart, workers, adminAddress, startedAtMillis,
 *  workerSpawnSpreadMillis?, workerStartupP95Millis?, workerStartupMaxMillis?,
 *  workerStartupPhaseP95Millis?}. Arrays keep the camelCase keys.
 */
final class MasterState
{
    public const RELOAD_SIGNAL = 1;   // SIGHUP
    public const STOP_SIGNAL = 15;    // SIGTERM

    /** read_master_state(). @throws \RuntimeException */
    public static function read(string $path): array
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            $reason = error_get_last()['message'] ?? 'unknown error';
            $reason = str_contains($reason, 'No such file') ? 'No such file or directory (os error 2)' : preg_replace('/^.*?: /', '', $reason);
            throw new \RuntimeException("cannot read PAM state {$path}: {$reason}");
        }
        try {
            $state = Json::decode($bytes);
        } catch (\JsonException $error) {
            throw new \RuntimeException("invalid PAM state {$path}: {$error->getMessage()}");
        }
        if (!is_array($state) || !is_int($state['pid'] ?? null) || !is_int($state['workers'] ?? null) || !is_int($state['startedAtMillis'] ?? null) || !is_int($state['version'] ?? null)) {
            throw new \RuntimeException("invalid PAM state {$path}: missing fields");
        }
        if ($state['version'] !== 1) {
            throw new \RuntimeException("unsupported PAM state version {$state['version']}");
        }
        $state += [
            'processStart' => null,
            'adminAddress' => null,
            'workerSpawnSpreadMillis' => null,
            'workerStartupP95Millis' => null,
            'workerStartupMaxMillis' => null,
            'workerStartupPhaseP95Millis' => null,
        ];
        return $state;
    }

    /** read() that returns null instead of throwing (running_state()). */
    public static function tryRead(string $path): ?array
    {
        try {
            return self::read($path);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /** master_is_running(): alive, not a zombie, and the same process start time. */
    public static function isRunning(array $state): bool
    {
        $pid = $state['pid'];
        if ($pid <= 0 || $pid > 2147483647 || !posix_kill($pid, 0)) {
            return false;
        }
        $stat = Proc::linuxStat($pid);
        if ($stat !== null && $stat['state'] === 'Z') {
            return false;
        }
        return $state['processStart'] === null || ($stat !== null && $stat['start'] === $state['processStart']);
    }

    /** signal_master(): signals only a verified master. @throws \RuntimeException */
    public static function signal(array $state, int $signal): void
    {
        if (!self::isRunning($state)) {
            throw new \RuntimeException("PAM master {$state['pid']} is not running");
        }
        if (!posix_kill($state['pid'], $signal)) {
            throw new \RuntimeException("cannot signal PAM master {$state['pid']}: " . posix_strerror(posix_get_last_error()));
        }
    }
}
