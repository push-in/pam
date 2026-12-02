<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

/** Runs a fixed session against the fake server and reports every outcome. */
function session(int $port): array
{
    $out = [];
    $try = static function (string $label, callable $call) use (&$out): void {
        try {
            $out[$label] = $call();
        } catch (\Throwable $error) {
            $out[$label] = ['error' => $error->getCode(), 'message' => $error->getMessage()];
        }
    };
    $h = pam_pg_connect(['host' => '127.0.0.1', 'port' => (string) $port, 'user' => 'pam', 'password' => 'secret', 'dbname' => 'e2e']);
    $try('version', static fn () => pam_pg_parameter($h, 'server_version'));
    $try('status', static fn () => pam_pg_status($h));
    $try('sum', static fn () => pam_pg_execute($h, 'SELECT ?::int + ?::int AS sum', [2, 40]));
    $try('sum-cached', static fn () => pam_pg_execute($h, 'SELECT ?::int + ?::int AS sum', [1, 1]));
    $try('named', static fn () => pam_pg_execute($h, 'SELECT :v::text AS echo', ['v' => 'héllo']));
    $try('rows', static fn () => pam_pg_execute($h, 'SELECT id, name FROM fake_rows'));
    $try('begin', static function () use ($h) { pam_pg_transaction($h, 0); return pam_pg_status($h); });
    $try('insert', static fn () => pam_pg_execute($h, 'INSERT INTO fake_rows VALUES (?)', ['x']));
    $try('commit', static function () use ($h) { pam_pg_transaction($h, 1); return pam_pg_status($h); });
    $try('error', static fn () => pam_pg_execute($h, 'SELECT boom'));
    $try('arity', static fn () => pam_pg_execute($h, 'SELECT ?::int + ?::int AS sum', [1]));
    $try('simple', static fn () => pam_pg_execute($h, 'UPDATE fake_rows SET a = 1', [], 1));
    $try('released', static function () use ($h) {
        pam_pg_release($h, 'SELECT ?::int + ?::int AS sum');
        return pam_pg_execute($h, 'SELECT ?::int + ?::int AS sum', [5, 5]);
    });
    pam_pg_close($h);
    $try('closed', static fn () => pam_pg_status($h));
    $try('wrong-password', static fn () => pam_pg_connect(['host' => '127.0.0.1', 'port' => (string) $port, 'user' => 'pam', 'password' => 'nope']));
    $try('bad-option', static fn () => pam_pg_connect(['bogus' => '1']));
    return $out;
}

Server::create(static function (Request $request, Response $response): mixed {
    return match ($request->path) {
        '/pg' => $response->header('content-type', 'application/json')
            ->send(json_encode(session((int) ($request->query()['port'] ?? 0)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        default => $response->status(404)->send('not found: ' . $request->path),
    };
})->listen($port);
