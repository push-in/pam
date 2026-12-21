<?php

declare(strict_types=1);

use Pam\Task\ProcessPool;

// Outside the request Fiber (CLI scripts, futures) a ProcessPool timeout
// kills the descendants of the command too, while the child stays in the
// caller's process group: a signal to the job (Ctrl+C, a closed terminal)
// still reaches it (push-in/pam-team#916). Linux only: it reads ps(1) state.

/** Polls until $pid is gone or a zombie. */
$gone = static function (int $pid): string {
    for ($attempt = 0; $attempt < 200; ++$attempt) {
        $state = trim((string) shell_exec('ps -o stat= -p ' . $pid . ' 2>/dev/null'));
        if ($state === '' || $state[0] === 'Z') {
            return 'gone';
        }
        usleep(10_000);
    }
    posix_kill($pid, 9);
    return 'alive';
};

$readPid = static function (string $file): int {
    for ($attempt = 0; $attempt < 500; ++$attempt) {
        $pid = (int) trim((string) @file_get_contents($file));
        if ($pid > 0) {
            return $pid;
        }
        usleep(10_000);
    }
    return 0;
};

$pool = new ProcessPool();

if (($argv[1] ?? '') === 'job') {
    // A job of its own (started by the outer run below): the child writes its
    // pid and process group, then waits until the job is signalled.
    $command = ['sh', '-c', 'echo $$ $(ps -o pgid= -p $$) > "$1"; exec sleep 30', 'sh', $argv[3]];
    $result = $argv[2] === 'run' ? $pool->run($command, timeout: 20) : $pool->submit($command, timeout: 20)->await();
    echo $result->kind->name, "\n";
    exit(0);
}

foreach (['run', 'submit'] as $mode) {
    foreach (['wait', 'exit 0'] as $tail) {
        $file = (string) tempnam(sys_get_temp_dir(), 'pam-pool-');
        // The grandchild is forked before the timeout and keeps running when
        // sh exits; with `wait`, sh only ends on the timeout's SIGTERM.
        $command = ['sh', '-c', 'sleep 30 & echo $! > "$1"; ' . $tail, 'sh', $file];
        $result = $mode === 'run' ? $pool->run($command, timeout: 0.4) : $pool->submit($command, timeout: 0.4)->await();
        $grandchild = $readPid($file);
        // Without a timeout nothing kills the grandchild: like any process
        // a command leaves behind, it outlives the command.
        echo $mode, ' ', $tail, ' ', $result->kind->name, ' grandchild=', $gone($grandchild), "\n";
        unlink($file);
    }
}

// A grandchild that ignores SIGTERM is killed when the grace period ends,
// even though its parent already exited and it was re-parented.
$file = (string) tempnam(sys_get_temp_dir(), 'pam-pool-');
$result = (new ProcessPool(terminationGrace: 0.2))->run(
    ['sh', '-c', '(trap "" TERM; exec sleep 30) & echo $! > "$1"; wait', 'sh', $file],
    timeout: 0.4,
);
echo 'term-ignored ', $result->kind->name, ' grandchild=', $gone($readPid($file)), "\n";
unlink($file);

// The job runs in a process group of its own, as a shell runs a job; the
// signal goes to that group, as the terminal sends Ctrl+C or the hangup.
foreach (['run', 'submit'] as $mode) {
    // Linux signal numbers: the engine may be built without pcntl.
    foreach ([2 => 'INT', 1 => 'HUP', 15 => 'TERM'] as $signal => $name) {
        $file = (string) tempnam(sys_get_temp_dir(), 'pam-pool-');
        $pipes = [];
        $job = proc_open(
            ['setsid', PHP_BINARY, __FILE__, 'job', $mode, $file],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $jobPid = proc_get_status($job)['pid'];
        $child = $readPid($file);
        [, $childGroup] = array_map('intval', explode(' ', trim((string) file_get_contents($file))) + [1 => 0]);
        posix_kill(-$jobPid, $signal);
        // Wait for the job itself, not for EOF on its stdout: a child that
        // survived could hold a copy of that descriptor.
        for ($attempt = 0; $attempt < 500 && proc_get_status($job)['running']; ++$attempt) {
            usleep(10_000);
        }
        $childState = $gone($child);
        posix_kill(-$jobPid, 9);
        stream_set_blocking($pipes[1], false);
        $output = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        proc_close($job);
        echo $mode, ' SIG', $name, ' ', $childGroup === $jobPid ? 'job-group' : 'other-group',
            ' child=', $childState, ' script=', $output === '' ? 'killed' : $output, "\n";
        unlink($file);
    }
}

// A missing program still fails before anything runs.
try {
    $pool->run(['pam-e2e-no-such-command']);
} catch (RuntimeException $error) {
    echo $error->getMessage(), "\n";
}
