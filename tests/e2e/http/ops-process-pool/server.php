<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\Task\ProcessPool;
use Pam\Task\ProcessResult;

use function Pam\Async\all;

$port = (int) (getenv('PAM_PORT') ?: 3000);

/** The grandchild writes its pid to $file; true while it is still running (zombies count as gone). */
$alive = static function (string $file): bool {
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        $pid = (int) trim((string) @file_get_contents($file));
        if ($pid > 0) {
            break;
        }
        usleep(10_000);
    }
    if ($pid <= 0) {
        throw new RuntimeException('the grandchild never wrote its pid');
    }
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        $state = trim((string) shell_exec('ps -o stat= -p ' . $pid . ' 2>/dev/null'));
        if ($state === '' || $state[0] === 'Z') {
            return false;
        }
        usleep(10_000);
    }
    posix_kill($pid, 9);
    return true;
};

/** A shell that backgrounds a long sleep and reports whether it leads its own group. */
$tree = static function (string $file, string $tail = 'wait'): array {
    return ['sh', '-c', 'sleep 30 & echo $! > "$1"; [ "$(ps -o pgid= -p $$ | tr -d " ")" = "$$" ] && echo own-group; ' . $tail, 'sh', $file];
};

$describe = static fn (ProcessResult $result): array => [
    'kind' => $result->kind->name,
    'exitCode' => $result->exitCode,
    'stdout' => $result->stdout,
];

Server::create(static function (Request $request, Response $response) use ($alive, $tree, $describe): Response {
    $file = tempnam(sys_get_temp_dir(), 'pam-pool-');
    try {
        return match ($request->path) {
            '/timeout-tree' => (static function () use ($response, $file, $alive, $tree, $describe): Response {
                $result = (new ProcessPool())->run($tree($file), timeout: 0.4);
                return $response->json($describe($result) + ['grandchild' => $alive($file) ? 'alive' : 'gone']);
            })(),
            // The command exits and leaves a background process behind.
            '/exit-leftover' => (static function () use ($response, $file, $alive, $tree, $describe): Response {
                $result = (new ProcessPool())->run($tree($file, 'exit 0'), timeout: 5.0);
                return $response->json($describe($result) + ['grandchild' => $alive($file) ? 'alive' : 'gone']);
            })(),
            // Output past the limit is dropped and flagged; the writer still exits normally.
            '/limit' => (static function () use ($response): Response {
                $pool = new ProcessPool(maxOutputBytes: 1000);
                $command = ['sh', '-c', 'head -c 200000 /dev/zero; head -c 200000 /dev/zero >&2'];
                $results = [$pool->run($command), $pool->submit($command)->await()];
                return $response->json(array_map(static fn (ProcessResult $r): array => [
                    $r->kind->name, $r->exitCode, strlen($r->stdout), strlen($r->stderr), $r->stdoutTruncated, $r->stderrTruncated,
                ], $results));
            })(),
            '/exact' => (static function () use ($response): Response {
                $pool = new ProcessPool(maxOutputBytes: 4);
                $result = $pool->run(['printf', 'abcd']);
                return $response->json([$result->stdout, $result->stdoutTruncated]);
            })(),
            // terminationGrace is the SIGTERM -> SIGKILL window: a child that traps TERM gets it.
            '/grace' => (static function () use ($response): Response {
                $command = ['sh', '-c', 'trap "echo term; sleep 0.2; echo done; exit 7" TERM; echo up; while :; do sleep 0.05; done'];
                $out = [];
                foreach (['0' => 0.0, '1' => 1.0] as $label => $grace) {
                    $pool = new ProcessPool(terminationGrace: $grace);
                    foreach ([$pool->run($command, timeout: 0.3), $pool->submit($command, timeout: 0.3)->await()] as $r) {
                        $out[] = [(string) $label, $r->kind->name, str_contains($r->stdout, "done\n")];
                    }
                }
                return $response->json($out);
            })(),
            '/stdin' => (static function () use ($response): Response {
                $pool = new ProcessPool();
                $input = str_repeat('0123456789abcdef', 64 * 1024);
                $results = all([$pool->submit(['cat'], $input), $pool->submit(['cat'], 'small')]);
                $direct = $pool->run(['cat'], $input);
                return $response->json([$direct->stdout === $input, $results[0]->stdout === $input, $results[1]->stdout]);
            })(),
            '/missing' => (static function () use ($response): Response {
                $out = [];
                foreach (['run', 'submit'] as $mode) {
                    try {
                        $pool = new ProcessPool();
                        $mode === 'run' ? $pool->run(['pam-e2e-no-such-command']) : $pool->submit(['pam-e2e-no-such-command'])->await();
                        $out[] = 'ran';
                    } catch (RuntimeException $error) {
                        $out[] = $error->getMessage();
                    }
                }
                return $response->json($out);
            })(),
            default => $response->status(404)->send('not found'),
        };
    } catch (\Throwable $error) {
        return $response->status(500)->json(['error' => $error->getMessage()]);
    } finally {
        @unlink($file);
    }
})->listen($port);
