<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

/** Automatic recovery of online applications (src/process_manager.rs supervise_applications). */
final class Supervisor
{
    private const SUPERVISION_INTERVAL_MILLIS = 250;

    /** One supervision pass; returns the earliest scheduled restart (epoch ms) or null. */
    public static function supervise(Paths $paths): ?int
    {
        $now = Manager::epochMillis();
        $earliest = null;
        foreach (Records::all($paths) as $record) {
            if ($record['desiredStateCode'] !== Records::STATE_ONLINE || !$record['autoRestart']) {
                continue;
            }
            $path = $paths->application($record['name']);
            $state = Records::runningState($record);
            if ($state !== null && MasterState::isRunning($state)) {
                if ($record['recoveryStateCode'] === Records::RECOVERY_STABILIZING
                    && max(0, $now - $state['startedAtMillis']) >= $record['minUptimeMillis']) {
                    $record['unstableRestartCount'] = 0;
                    $record['nextRestartAtMillis'] = null;
                    $record['recoveryStateCode'] = Records::RECOVERY_HEALTHY;
                    Records::write($path, $record);
                }
                continue;
            }
            if ($record['recoveryStateCode'] === Records::RECOVERY_CIRCUIT_OPEN) {
                continue;
            }
            if ($record['recoveryStateCode'] !== Records::RECOVERY_BACKOFF || $record['nextRestartAtMillis'] === null) {
                fwrite(STDERR, "pamd: \"{$record['name']}\" is not running any more; scheduling a restart\n");
                $record['lastExitDetectedAtMillis'] = $now;
                $record['lastRecoveryStartedAtMillis'] = null;
                $record['lastRecoveryReadyAtMillis'] = null;
                $record = self::scheduleRecovery($record, $now);
                $earliest = self::earliest($earliest, $record['nextRestartAtMillis']);
                Records::write($path, $record);
                continue;
            }
            if ($record['nextRestartAtMillis'] > $now) {
                $earliest = self::earliest($earliest, $record['nextRestartAtMillis']);
                continue;
            }
            $record['lastRecoveryStartedAtMillis'] = Manager::epochMillis();
            try {
                Manager::restartRecord($record, false, false, null);
                $record['lastRecoveryReadyAtMillis'] = Manager::epochMillis();
                $record['totalAutoRestartCount']++;
                $record['nextRestartAtMillis'] = null;
                $record['recoveryStateCode'] = Records::RECOVERY_STABILIZING;
            } catch (\RuntimeException $error) {
                fwrite(STDERR, "pamd could not recover \"{$record['name']}\": {$error->getMessage()}\n");
                $record = self::scheduleRecovery($record, Manager::epochMillis());
                $earliest = self::earliest($earliest, $record['nextRestartAtMillis']);
            }
            Records::write($path, $record);
        }
        return $earliest;
    }

    /** schedule_recovery(): exponential backoff, circuit open past the unstable-restart budget. */
    public static function scheduleRecovery(array $record, int $now): array
    {
        $record['unstableRestartCount'] = min($record['unstableRestartCount'] + 1, 4294967295);
        if ($record['unstableRestartCount'] > $record['maxUnstableRestarts']) {
            $record['recoveryStateCode'] = Records::RECOVERY_CIRCUIT_OPEN;
            $record['nextRestartAtMillis'] = null;
            return $record;
        }
        $exponent = min(max($record['unstableRestartCount'] - 1, 0), 20);
        $delay = min($record['restartDelayMillis'] * (1 << $exponent), $record['restartBackoffMaxMillis']);
        $record['recoveryStateCode'] = Records::RECOVERY_BACKOFF;
        $record['nextRestartAtMillis'] = $now + $delay;
        return $record;
    }

    private static function earliest(?int $current, ?int $candidate): ?int
    {
        if ($current === null) {
            return $candidate;
        }
        return $candidate === null ? $current : min($current, $candidate);
    }

    /** next_supervision_delay() in seconds. */
    public static function nextDelay(int $nowMillis, ?int $earliestRestart): float
    {
        if ($earliestRestart === null) {
            return self::SUPERVISION_INTERVAL_MILLIS / 1000;
        }
        return min(max($earliestRestart - $nowMillis, 1), self::SUPERVISION_INTERVAL_MILLIS) / 1000;
    }
}
