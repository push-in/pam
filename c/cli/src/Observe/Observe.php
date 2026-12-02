<?php

declare(strict_types=1);

namespace Pam\Cli\Observe;

use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;

/** Base of the commands that boot an app script and report on the runtime. */
abstract class Observe implements Command
{
    /** runtimeInfo, routesInfo or runtimeDiagnostics */
    abstract protected function report(): string;

    /** Diagnostics section printed alone (memory, fibers, connections). */
    protected function section(): ?string
    {
        return null;
    }

    /** Environment flag set before the app boots (PAM_DIAGNOSTICS, PAM_PROFILE, PAM_TRACE). */
    protected function flag(): ?string
    {
        return null;
    }

    public function run(array $args, Io $io): int
    {
        // The target first: the C core starts the full engine (runtime
        // prelude included) only when it names a file (main.c).
        $target = $args[0] ?? 'index.php';
        if (!file_exists($target)) {
            throw Fail::cannotOpen($target);
        }
        if (!is_file($target)) {
            throw new Fail("{$target} is not a file", Fail::NOT_A_FILE);
        }
        $script = realpath($target);
        if ($script === false) {
            throw Fail::cannotOpen($target);
        }
        $flag = $this->flag();
        if ($flag !== null) {
            putenv("{$flag}=1");
            \Pam\Diagnostics\Channel::initialize();
            \Pam\Diagnostics\Profiler::initialize();
        }
        throw new BootScript($script, array_slice($args, 1), $this->report(), $this->section(), $io);
    }
}
