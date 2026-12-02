<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LiveDashboard;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\ManagerDashboard;
use Pam\Cli\Ops\Manager\Paths;
use Pam\Cli\Ops\Term;

/** `pam dashboard [FILE.html | --output FILE.html]`: a private static HTML snapshot (never overwrites). */
final class Dashboard implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['dashboard'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('dashboard', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        $output = match (true) {
            $args === [] => 'pam-dashboard.html',
            count($args) === 1 && $args[0] !== '--output' => $args[0],
            count($args) === 2 && $args[0] === '--output' => $args[1],
            default => throw new \RuntimeException('dashboard accepts one output path or --output FILE.html'),
        };
        if (self::extension($output) !== 'html') {
            throw new \RuntimeException('dashboard output must use the .html extension');
        }
        $parent = self::parent($output);
        if ($parent !== '' && !is_dir($parent) && !@mkdir($parent, 0777, true) && !is_dir($parent)) {
            throw new \RuntimeException('cannot create dashboard directory: ' . LiveDashboard::osError());
        }
        $html = ManagerDashboard::render(ManagerDashboard::applications(Paths::load()));
        if (strlen($html) > LiveDashboard::MAX_DASHBOARD_BYTES) {
            throw new \RuntimeException('manager dashboard exceeds the 2 MiB safety limit');
        }
        $previous = umask(0077);
        try {
            $file = @fopen($output, 'x');
        } finally {
            umask($previous);
        }
        if ($file === false) {
            throw new \RuntimeException("cannot create new manager dashboard {$output}: " . LiveDashboard::osError());
        }
        try {
            if (@fwrite($file, $html) !== strlen($html) || !fflush($file) || !@fsync($file)) {
                throw new \RuntimeException('cannot persist manager dashboard: ' . LiveDashboard::osError());
            }
        } finally {
            fclose($file);
        }
        Term::stdout($io)->line("Wrote private PAM manager dashboard to {$output}");
        return 0;
    }

    /** Rust Path::extension(). */
    private static function extension(string $path): ?string
    {
        $name = basename(rtrim($path, '/'));
        if ($name === '' || $name === '..' || $name === '.') {
            return null;
        }
        $dot = strrpos($name, '.');
        return $dot === false || $dot === 0 ? null : substr($name, $dot + 1);
    }

    /** Rust Path::parent() ("" for a bare file name). */
    private static function parent(string $path): string
    {
        $trimmed = rtrim($path, '/');
        $slash = strrpos($trimmed, '/');
        if ($slash === false) {
            return '';
        }
        return $slash === 0 ? '/' : substr($trimmed, 0, $slash);
    }
}
