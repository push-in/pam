<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// pcntl_signal() in a request ends with it (push-in/pam-team#1242): each signal
// gets the bootstrap's PHP handler back, and one PHP did not handle at boot
// gets the worker's own disposition back. The signal masks come from
// /proc/self/status, so the check needs pcntl and Linux; signals.py skips it
// elsewhere.
$port = (int) (getenv('PAM_PORT') ?: 3000);
$masks = static function (): ?string {
    $status = @file_get_contents('/proc/self/status');
    if ($status === false || preg_match_all('/^(SigIgn|SigCgt):\s*(\S+)$/m', $status, $found) !== 2) {
        return null;
    }
    return implode(',', $found[2]);
};
$bootHandler = static function (int $signal): void {
};
if (extension_loaded('pcntl')) {
    pcntl_signal(SIGUSR1, $bootHandler);
}

Server::create(static function (Request $request, Response $response) use ($masks, $bootHandler): Response {
    if (!extension_loaded('pcntl')) {
        return $response->json(['pcntl' => false, 'masks' => $masks()]);
    }
    if ($request->path === '/set') {
        // the worker's SIGTERM handler, ignored: the worker would no longer stop gracefully
        pcntl_signal(SIGTERM, SIG_IGN);
        pcntl_signal(SIGUSR1, static function (int $signal): void {
        });
        pcntl_signal(SIGUSR2, static function (int $signal): void {
        });
    }
    return $response->json([
        'pcntl' => true,
        'masks' => $masks(),
        'term' => pcntl_signal_get_handler(SIGTERM) === SIG_DFL,
        'usr1' => pcntl_signal_get_handler(SIGUSR1) === $bootHandler,
        'usr2' => pcntl_signal_get_handler(SIGUSR2) === SIG_DFL,
    ]);
})->listen($port);
