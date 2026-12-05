<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Artifacts;
use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Ops\Args;
use Pam\Cli\Ops\DevWatcher;
use Pam\Cli\Ops\Errors;
use Pam\Cli\Ops\Executable;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Proc;
use Pam\Cli\Ops\Term;
use Pam\Cli\Project;

/**
 * `pam dev [script.php] [arguments...]` (src/dev.rs, src/dev_event.rs and the
 * `dev` branch of src/main.rs): runs `pam <script>` with PAM_DEV_CHILD=1 and
 * restarts it when PHP, Composer or env files under the script's directory
 * change. The child is tracked by PID and only that PID is ever signalled
 * (SIGINT, then SIGKILL after 2 s).
 *
 * The loop blocks in stream_select() on the inotify descriptor and a
 * self-pipe written by the signal handlers (SIGCHLD, SIGINT, SIGTERM, SIGHUP), so an
 * idle session uses no CPU. With PAM_DEV_EVENTS=1|json|jsonl, versioned
 * `@pam-event {json}` lines go to stderr.
 */
final class Dev implements Command
{
    private const RELOAD_DEBOUNCE_MICROSECONDS = 150000;
    private const CHILD_SHUTDOWN_TIMEOUT = 2.0;

    private const SESSION_STARTING = 1;
    private const SESSION_READY = 2;
    private const CHANGE_DETECTED = 3;
    private const RELOAD_STARTED = 4;
    private const RELOAD_SUCCEEDED = 5;
    private const RUNTIME_EXITED = 7;
    private const SESSION_STOPPED = 8;
    private const SURFACE_SERVER = 1;

    private bool $stopped = false;
    /** @var resource|null */
    private $wakeRead = null;
    /** @var resource|null */
    private $wakeWrite = null;
    private int $sequence = 0;
    private ?string $sessionId = null;
    private ?Io $io = null;

    public static function names(): array
    {
        return ['dev'];
    }

    public function run(array $args, Io $io): int
    {
        // The development artifact budget applies before the session and the
        // regenerable outputs are cleaned once it ends (src/main.rs).
        $cwd = getcwd();
        $project = $cwd === false ? null : Project::discoverCleanable($cwd);
        if ($project !== null) {
            Artifacts::enforceDevBudget($project, Artifacts::devBudget(), $io);
        }
        // A PAM Desktop project delegates to its `desktop` package command:
        // `pam dev [args]` runs `desktop dev [args or .]`.
        if ($project !== null && $project->kind === Project::DESKTOP) {
            $desktop = null;
            foreach ($project->registeredCommands() as $command) {
                if ($command->name === 'desktop') {
                    $desktop = $command;
                    break;
                }
            }
            if ($desktop === null) {
                throw new Fail('PAM Desktop is not installed; run `pam composer install` and retry `pam dev`');
            }
            return $this->finish($project, $io, fn (): int => $desktop->run($project, ['dev', ...($args === [] ? ['.'] : $args)], $io, true));
        }
        $script = array_shift($args) ?? 'index.php';
        if ($script === '--help' || $script === '-h') {
            return \Pam\Cli\Process::printHelp('dev') ? 0 : Proc::foreground([Executable::path(), 'help', 'dev']);
        }
        $script = Args::resolveScript($script);
        $this->io = $io;
        return $this->finish($project, $io, function () use ($io, $script, $args): int {
            try {
                return $this->session($io, $script, $args);
            } catch (\RuntimeException $error) {
                throw $error instanceof \Pam\Cli\Fail ? $error : Errors::dev($error->getMessage());
            }
        });
    }

    /** finish_dev_with_artifact_budget(): clean_after_dev() whatever the outcome. */
    private function finish(?Project $project, Io $io, \Closure $outcome): int
    {
        try {
            $status = $outcome();
        } catch (\RuntimeException $error) {
            if ($project !== null) {
                try {
                    Artifacts::clean($project, true, false, false, $io, false);
                } catch (\RuntimeException $cleanup) {
                    $io->errLine("PAM could not complete the post-dev artifact check: {$cleanup->getMessage()}");
                }
            }
            throw $error;
        }
        if ($project !== null) {
            try {
                Artifacts::clean($project, true, false, false, $io, false);
            } catch (\RuntimeException $cleanup) {
                throw $cleanup instanceof Fail ? $cleanup : new Fail($cleanup->getMessage());
            }
        }
        return $status;
    }

    /** @param list<string> $arguments */
    private function session(Io $io, string $script, array $arguments): int
    {
        $root = dirname($script);
        $this->installSignals();
        $watcher = new DevWatcher($root);
        $this->emit(self::SESSION_STARTING, $root, new \stdClass());
        $child = $this->spawnChild($script, $arguments);
        $ui = Term::stderr($io);
        $ui->line($ui->brand('PAM / DEV MATRIX') . '  ' . $ui->muted('hot reload active'));
        $ui->line($ui->rule());
        $ui->line($ui->status('ok', 'Watching') . ' ' . $ui->command($root));
        $ui->line($ui->muted('  Ctrl+C stops the development runtime.'));
        $this->emit(self::SESSION_READY, $root, ['processId' => $child]);

        try {
            while (!$this->stopped) {
                $this->waitForActivity($watcher);
                if ($this->stopped) {
                    break;
                }
                if ($watcher->changed()) {
                    $this->emit(self::CHANGE_DETECTED, $root, new \stdClass());
                    usleep(self::RELOAD_DEBOUNCE_MICROSECONDS);
                    $watcher->settle();
                    $ui->line("\n" . $ui->status('warn', 'Change detected · reloading runtime'));
                    if ($child !== null) {
                        $this->emit(self::RELOAD_STARTED, $root, new \stdClass());
                        Proc::stop($child, SIGINT, self::CHILD_SHUTDOWN_TIMEOUT);
                    }
                    $child = $this->spawnChild($script, $arguments);
                    $this->emit(self::RELOAD_SUCCEEDED, $root, ['processId' => $child]);
                    continue;
                }
                if ($child !== null) {
                    $status = Proc::waitStatus($child);
                    if ($status !== null) {
                        $ui->line($ui->status('warn', 'Runtime exited with ' . Proc::describeWaitStatus($status) . ' · waiting for a file change'));
                        $this->emit(self::RUNTIME_EXITED, $root, ['exitCode' => pcntl_wifexited($status) ? pcntl_wexitstatus($status) : null]);
                        $child = null;
                    }
                }
            }
        } finally {
            if ($child !== null) {
                Proc::stop($child, SIGINT, self::CHILD_SHUTDOWN_TIMEOUT);
            }
            $watcher->close();
        }
        $ui->line($ui->status('info', 'Development runtime stopped'));
        $this->emit(self::SESSION_STOPPED, $root, new \stdClass());
        return 0;
    }

    /** @param list<string> $arguments */
    private function spawnChild(string $script, array $arguments): int
    {
        $environment = getenv();
        $environment['PAM_DEV_CHILD'] = '1';
        try {
            // On Linux the kernel sends the runtime SIGTERM if this supervisor dies
            // without stopping it (SIGKILL, crash), so it never keeps the port as an orphan.
            return Proc::spawn([Executable::path(), $script, ...$arguments], $environment, null, [], false, SIGTERM);
        } catch (\RuntimeException $error) {
            throw new \RuntimeException("cannot start the Pam development process: {$error->getMessage()}");
        }
    }

    /**
     * Blocks until a file event, a signal (child exit, Ctrl+C) or, without
     * inotify, the next 250 ms poll.
     */
    private function waitForActivity(DevWatcher $watcher): void
    {
        $read = [$this->wakeRead];
        if ($watcher->eventDriven()) {
            $read[] = $watcher->stream();
            $seconds = null;
            $microseconds = null;
        } else {
            $seconds = 0;
            $microseconds = (int) (DevWatcher::POLL_INTERVAL * 1e6);
        }
        $write = $except = null;
        $ready = @stream_select($read, $write, $except, $seconds, $microseconds);
        if ($ready > 0 && in_array($this->wakeRead, $read, true)) {
            while (@fread($this->wakeRead, 256) !== '') {
            }
        }
    }

    private function installSignals(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new \RuntimeException('cannot create the development signal listener');
        }
        [$this->wakeRead, $this->wakeWrite] = $pair;
        stream_set_blocking($this->wakeRead, false);
        stream_set_blocking($this->wakeWrite, false);
        pcntl_async_signals(true);
        $wake = function (): void {
            @fwrite($this->wakeWrite, "\0");
        };
        pcntl_signal(SIGCHLD, static fn () => $wake());
        $stop = function () use ($wake): void {
            $this->stopped = true;
            $wake();
        };
        // SIGTERM (systemd, `kill`, container runtimes) and SIGHUP (closed
        // terminal) stop the runtime like Ctrl+C: their default action would
        // end the supervisor alone and leave the runtime orphaned on its port.
        pcntl_signal(SIGINT, static fn () => $stop());
        pcntl_signal(SIGTERM, static fn () => $stop());
        pcntl_signal(SIGHUP, static fn () => $stop());
    }

    private function emit(int $event, string $root, array|\stdClass $data): void
    {
        $mode = strtolower((string) getenv('PAM_DEV_EVENTS'));
        if (!in_array($mode, ['1', 'json', 'jsonl'], true)) {
            return;
        }
        $this->sessionId ??= getmypid() . '-' . (int) floor(microtime(true) * 1000);
        $envelope = Json::sorted([
            'schemaVersion' => 1,
            'eventCode' => $event,
            'surfaceCode' => self::SURFACE_SERVER,
            'sessionId' => $this->sessionId,
            'sequence' => ++$this->sequence,
            'occurredAtUnixMs' => (int) floor(microtime(true) * 1000),
            'projectRoot' => $root,
            'data' => $data,
        ]);
        $this->io?->err('@pam-event ' . Json::encode($envelope) . "\n");
    }
}
