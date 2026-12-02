<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\Process\Command;

$port = (int) (getenv('PAM_PORT') ?: 3000);

$describe = static fn (\Pam\Process\CommandResult $result): array => [
    'kind' => $result->kind->name,
    'exitCode' => $result->exitCode,
    'stdout' => $result->stdout,
    'stderr' => $result->stderr,
];

Server::create(static function (Request $request, Response $response) use ($describe): Response {
    try {
        return match ($request->path) {
            '/echo' => $response->json($describe(Command::run(['echo', 'hello', 'world']))),
            '/cat' => $response->json($describe(Command::run(['cat'], "line one\nline two\n"))),
            '/cat-large' => (static function () use ($response): Response {
                $input = str_repeat('0123456789abcdef', 64 * 1024); // 1 MiB through stdin and stdout
                $result = Command::run(['cat'], $input);
                return $response->json([
                    'kind' => $result->kind->name,
                    'same' => $result->stdout === $input,
                ]);
            })(),
            '/stderr' => $response->json($describe(Command::run(['sh', '-c', 'echo out; echo err >&2; exit 3']))),
            '/signalled' => $response->json($describe(Command::run(['sh', '-c', 'kill -9 $$']))),
            '/timeout' => (static function () use ($response, $describe): Response {
                $start = hrtime(true);
                $result = Command::run(['sh', '-c', 'echo started; exec sleep 5'], timeout: 0.3);
                $elapsed = (hrtime(true) - $start) / 1e9;
                return $response->json($describe($result) + ['fast' => $elapsed < 1.5]);
            })(),
            '/timeout-group' => (static function () use ($response): Response {
                // a grandchild holding stdout must not keep the request waiting
                $start = hrtime(true);
                $result = Command::run(['sh', '-c', 'sleep 5 & sleep 5; echo never'], timeout: 0.3);
                $elapsed = (hrtime(true) - $start) / 1e9;
                return $response->json(['kind' => $result->kind->name, 'stdout' => $result->stdout, 'fast' => $elapsed < 1.5]);
            })(),
            '/limit' => (static function () use ($response): Response {
                $result = Command::run(['head', '-c', '200000', '/dev/zero'], maxOutputBytes: 1000);
                return $response->json(['kind' => $result->kind->name, 'length' => strlen($result->stdout)]);
            })(),
            '/limit-small' => (static function () use ($response): Response {
                $result = Command::run(['printf', 'abcdefghij'], maxOutputBytes: 4);
                return $response->json(['kind' => $result->kind->name, 'stdout' => $result->stdout]);
            })(),
            '/missing' => $response->json($describe(Command::run(['pam-e2e-no-such-command']))),
            default => $response->status(404)->send('not found'),
        };
    } catch (\Throwable $error) {
        return $response->status(500)->json(['error' => $error->getMessage()]);
    }
})->listen($port);
