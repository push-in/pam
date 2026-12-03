<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Ops\Fs;

/**
 * ManagerPaths (src/process_manager.rs): the per-user state tree.
 *
 * Base: $PAM_MANAGER_STATE_DIR, else $XDG_STATE_HOME/pam, else ~/.local/state/pam.
 */
final class Paths
{
    private function __construct(
        public readonly string $base,
        public readonly string $applications,
        public readonly string $runtime,
        public readonly string $logs,
        public readonly string $deployments,
        public readonly string $traffic,
        public readonly string $history,
    ) {
    }

    public static function locate(): self
    {
        $base = self::env('PAM_MANAGER_STATE_DIR');
        if ($base === null) {
            $state = self::env('XDG_STATE_HOME');
            if ($state !== null) {
                $base = "{$state}/pam";
            } else {
                $home = self::env('HOME') ?? throw new \RuntimeException('cannot locate PAM state; set XDG_STATE_HOME');
                $base = "{$home}/.local/state/pam";
            }
        }
        return new self($base, "{$base}/applications", "{$base}/runtime", "{$base}/logs", "{$base}/deployments", "{$base}/traffic", "{$base}/history");
    }

    /** Locates the tree and creates every directory 0700. */
    public static function load(): self
    {
        $paths = self::locate();
        foreach ([$paths->applications, $paths->runtime, $paths->logs, $paths->deployments, $paths->traffic, $paths->history] as $directory) {
            Fs::secureDirectory($directory);
        }
        return $paths;
    }

    public function application(string $name): string { return "{$this->applications}/{$name}.json"; }
    public function deployment(string $name): string { return "{$this->deployments}/{$name}.json"; }
    public function trafficConfig(string $name): string { return "{$this->traffic}/{$name}.json"; }
    public function trafficState(string $name): string { return "{$this->runtime}/traffic-{$name}.json"; }
    public function trafficMetrics(string $name): string { return "{$this->traffic}/{$name}.metrics.json"; }
    public function resourceHistory(string $name): string { return "{$this->history}/{$name}.json"; }
    public function liveDashboardConfig(): string { return "{$this->base}/live-dashboard.json"; }
    public function liveDashboardState(): string { return "{$this->runtime}/live-dashboard.json"; }

    /** sizeof(sockaddr_un.sun_path): 104 on macOS, 108 on Linux. */
    public const SUN_PATH_LENGTH = PHP_OS_FAMILY === 'Darwin' ? 104 : 108;

    /** daemon_socket_path(): $PAM_MANAGER_RUNTIME_DIR, else $XDG_RUNTIME_DIR/pam, else <runtime>/daemon. */
    public static function daemonSocket(): string
    {
        $base = self::env('PAM_MANAGER_RUNTIME_DIR');
        if ($base === null) {
            $runtime = self::env('XDG_RUNTIME_DIR');
            $base = $runtime !== null ? "{$runtime}/pam" : self::load()->runtime . '/daemon';
        }
        Fs::secureDirectory($base);
        return "{$base}/pamd.sock";
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        return is_string($value) && $value !== '' ? $value : null;
    }
}
