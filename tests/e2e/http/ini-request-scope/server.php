<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// Changed by the bootstrap: requests must find this value, not php.ini's.
ini_set('precision', '12');

$port = (int) (getenv('PAM_PORT') ?: 3000);
$settings = static fn (): array => [
    ini_get('max_execution_time'),
    ini_get('precision'),
    ini_get('memory_limit'),
    ini_get('include_path'),
    error_reporting(),
];
$boot = $settings();
$show = static fn (Response $response): Response => $response->json([
    'boot' => $settings() === $boot,
    'precision' => ini_get('precision'),
]);

Server::create(static function (Request $request, Response $response) use ($show): Response {
    switch ($request->path) {
        case '/show':
            return $show($response);
        case '/set':
            set_time_limit(2);
            ini_set('precision', '3');
            ini_set('memory_limit', '64M');
            set_include_path('/nonexistent');
            error_reporting(E_ERROR);
            return $show($response);
        case '/burn':
            // 0.7 s of CPU time: what a leaked set_time_limit() timer counts
            $start = getrusage();
            $used = static function () use ($start): float {
                $now = getrusage();
                return ($now['ru_utime.tv_sec'] - $start['ru_utime.tv_sec'])
                    + ($now['ru_utime.tv_usec'] - $start['ru_utime.tv_usec']) / 1e6
                    + ($now['ru_stime.tv_sec'] - $start['ru_stime.tv_sec'])
                    + ($now['ru_stime.tv_usec'] - $start['ru_stime.tv_usec']) / 1e6;
            };
            $spins = 0;
            while ($used() < 0.7) {
                $spins++;
            }
            return $show($response);
        case '/ini-restore':
            ini_restore('precision');
            return $show($response);
        case '/set-wait':
            // change a directive, then stay suspended while other requests run
            ini_set('precision', (string) $request->getQuery('precision', '4'));
            \Pam\Async\delay((int) $request->getQuery('ms', '500') / 1000);
            return $show($response);
    }
    return $response->status(404)->send('not found');
})->listen($port);
