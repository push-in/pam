<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

/**
 * src/resource_monitor.rs: RSS, threads and process count of a process tree,
 * plus the cgroup v2 limits of its root. Field order is the Rust
 * ResourceSnapshot order (it is serialized inside the application JSON).
 */
final class ResourceMonitor
{
    private const MAX_PROCESSES = 65536;

    public const ALERT_HEALTHY = 1;
    public const ALERT_MEMORY_WARNING = 2;
    public const ALERT_TASK_WARNING = 3;
    public const ALERT_MEMORY_AND_TASK_WARNING = 4;
    public const ALERT_UNAVAILABLE = 5;

    /** ResourceSnapshot::default(). */
    public static function empty(): array
    {
        return [
            'rssBytes' => 0,
            'tasks' => 0,
            'processes' => 0,
            'observed' => false,
            'cgroupMemoryMaxBytes' => null,
            'cgroupTaskMaxCount' => null,
        ];
    }

    /** process_tree(): the snapshot of $rootPid and all its descendants. */
    public static function processTree(int $rootPid, string $procRoot = '/proc'): array
    {
        $snapshot = self::empty();
        $directory = @opendir($procRoot);
        if ($directory === false) {
            return $snapshot;
        }
        $children = [];
        $seen = 0;
        while (($entry = readdir($directory)) !== false && $seen < self::MAX_PROCESSES) {
            $seen++;
            if (!ctype_digit($entry)) {
                continue;
            }
            $stat = @file_get_contents("{$procRoot}/{$entry}/stat");
            if ($stat === false) {
                continue;
            }
            $parent = self::statParent($stat);
            if ($parent !== null) {
                $children[$parent][] = (int) $entry;
            }
        }
        closedir($directory);
        $pending = [$rootPid];
        $visited = [];
        while ($pending !== []) {
            $pid = array_pop($pending);
            if (isset($visited[$pid])) {
                continue;
            }
            $visited[$pid] = true;
            $status = @file_get_contents("{$procRoot}/{$pid}/status");
            if ($status !== false) {
                $snapshot['observed'] = true;
                $snapshot['processes']++;
                $snapshot['rssBytes'] += self::statusValue($status, 'VmRSS:') * 1024;
                $snapshot['tasks'] += self::statusValue($status, 'Threads:');
            }
            foreach ($children[$pid] ?? [] as $child) {
                $pending[] = $child;
            }
        }
        $cgroup = self::cgroupDirectory($rootPid, $procRoot);
        if ($cgroup !== null) {
            $snapshot['cgroupMemoryMaxBytes'] = self::readLimit("{$cgroup}/memory.max");
            $snapshot['cgroupTaskMaxCount'] = self::readLimit("{$cgroup}/pids.max");
        }
        return $snapshot;
    }

    /** resource_alert_state() of src/process_manager.rs. */
    public static function alertState(array $record, array $resources): int
    {
        if (!$resources['observed']) {
            return self::ALERT_UNAVAILABLE;
        }
        $memoryLimit = $record['memoryWarningBytes'] ?? null;
        $taskLimit = $record['taskWarningCount'] ?? null;
        $memory = $memoryLimit !== null && $resources['rssBytes'] >= $memoryLimit;
        $tasks = $taskLimit !== null && $resources['tasks'] >= $taskLimit;
        return match (true) {
            $memory && $tasks => self::ALERT_MEMORY_AND_TASK_WARNING,
            $memory => self::ALERT_MEMORY_WARNING,
            $tasks => self::ALERT_TASK_WARNING,
            default => self::ALERT_HEALTHY,
        };
    }

    /** Snapshot of a record's master when it is online, else the empty snapshot. */
    public static function forState(?array $state): array
    {
        return $state !== null && MasterState::isRunning($state) ? self::processTree($state['pid']) : self::empty();
    }

    public static function statParent(string $stat): ?int
    {
        $close = strrpos($stat, ') ');
        if ($close === false) {
            return null;
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 2)));
        return isset($fields[1]) && ctype_digit($fields[1]) ? (int) $fields[1] : null;
    }

    private static function statusValue(string $status, string $key): int
    {
        foreach (explode("\n", $status) as $line) {
            if (str_starts_with($line, $key)) {
                $value = preg_split('/\s+/', trim(substr($line, strlen($key))))[0] ?? '';
                return ctype_digit($value) ? (int) $value : 0;
            }
        }
        return 0;
    }

    private static function cgroupDirectory(int $pid, string $procRoot): ?string
    {
        $contract = @file_get_contents("{$procRoot}/{$pid}/cgroup");
        if ($contract === false) {
            return null;
        }
        foreach (explode("\n", $contract) as $line) {
            if (!str_starts_with($line, '0::/')) {
                continue;
            }
            $relative = substr($line, 4);
            foreach (explode('/', $relative) as $component) {
                if ($component === '.' || $component === '..') {
                    return null;
                }
            }
            $relative = trim(preg_replace('#/+#', '/', $relative), '/');
            return $relative === '' ? '/sys/fs/cgroup' : "/sys/fs/cgroup/{$relative}";
        }
        return null;
    }

    private static function readLimit(string $path): ?int
    {
        $value = @file_get_contents($path);
        if ($value === false) {
            return null;
        }
        $value = trim($value);
        return ctype_digit($value) && strlen($value) <= 20 ? (int) $value : null;
    }
}
