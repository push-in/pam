<?php

declare(strict_types=1);

use Pam\Task\ProcessPool;

// Outside the request Fiber (CLI scripts, futures) ProcessPool starts the
// child through setsid(1), so a timeout kills the whole tree and what the
// command leaves behind dies with it (push-in/pam-team#916). Linux only:
// macOS ships no setsid(1) and keeps the best-effort group.
$gone = static function (string $file): string {
    $pid = 0;
    for ($attempt = 0; $attempt < 100 && $pid <= 0; ++$attempt) {
        $pid = (int) trim((string) @file_get_contents($file));
        usleep(10_000);
    }
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        $state = trim((string) shell_exec('ps -o stat= -p ' . $pid . ' 2>/dev/null'));
        if ($state === '' || $state[0] === 'Z') {
            return 'gone';
        }
        usleep(10_000);
    }
    posix_kill($pid, 9);
    return 'alive';
};

$pool = new ProcessPool();
foreach (['run', 'submit'] as $mode) {
    foreach (['wait', 'exit 0'] as $tail) {
        $file = tempnam(sys_get_temp_dir(), 'pam-pool-');
        $command = ['sh', '-c', 'sleep 30 & echo $! > "$1"; [ "$(ps -o pgid= -p $$ | tr -d " ")" = "$$" ] && echo own-group; ' . $tail, 'sh', $file];
        $result = $mode === 'run' ? $pool->run($command, timeout: 0.4) : $pool->submit($command, timeout: 0.4)->await();
        echo $mode, ' ', $result->kind->name, ' ', trim($result->stdout), ' grandchild=', $gone($file), "\n";
        unlink($file);
    }
}

// A missing program still fails before anything runs, as without setsid.
try {
    $pool->run(['pam-e2e-no-such-command']);
} catch (RuntimeException $error) {
    echo $error->getMessage(), "\n";
}
