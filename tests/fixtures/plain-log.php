<?php

declare(strict_types=1);

// A handler without a framework that logs through the runtime
// (push-in/pam-team#233, #230), and a route that only the watchdog stops
// (#505: its record while other workers log).

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\Observability\Telemetry;

Server::create(static function (Request $request, Response $response): Response {
    switch ($request->path) {
        case '/burst':
            // Records of about 1 KB, written as fast as the worker can: the
            // workers of the cluster log at the same time.
            $worker = getenv('PAM_WORKER_ID') ?: 'standalone';
            for ($index = 0; $index < 200; $index++) {
                Telemetry::log('info', 'burst', ['worker' => $worker, 'index' => $index, 'padding' => str_repeat('p', 900)]);
            }

            return $response->send('logged');
        case '/huge':
            Telemetry::log('error', 'huge ' . str_repeat('m', 6000), [
                'sql' => 'SELECT ' . str_repeat('ç', 50_000),
                'rows' => [str_repeat('r', 9000), 'short'],
            ]);

            return $response->send('logged');
        case '/spin':
            $spins = 0;
            while ($spins >= 0) {
                $spins = ($spins + 1) & 0x3fffffff;
            }

            return $response->send('unreachable');
        case '/invalid-utf8':
            // An exception message that copies the request, with bytes that
            // are not UTF-8.
            throw new RuntimeException("cannot parse \xff\xfe as a date");
        default:
            return $response->json(['message' => 'pong']);
    }
})->listen((int) getenv('PAM_TEST_PORT'), '127.0.0.1', [
    'exposeErrors' => true,
] + (getenv('PAM_TEST_REQUEST_TIMEOUT') ? ['requestTimeoutMs' => (int) getenv('PAM_TEST_REQUEST_TIMEOUT')] : []));
