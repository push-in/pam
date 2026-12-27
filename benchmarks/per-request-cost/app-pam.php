<?php

declare(strict_types=1);

// The benchmark app on PAM: `pam start app-pam.php --workers 1`.
//   /         13 bytes, nothing else
//   /headers  the same body, reads every request header and cookie, adds 10 response headers
//   /count    requests this worker served (proves one long-lived worker)
//   /settings PHP settings of the live worker (not timed)

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

require __DIR__ . '/settings.php';

$served = 0;

Server::create(static function (Request $request, Response $response) use (&$served): mixed {
    $served++;
    switch ($request->path) {
        case '/':
            return $response->send('Hello, World!');
        case '/headers':
            $seen = count($request->headers()) + count($_COOKIE);
            foreach (PER_REQUEST_COST_RESPONSE_HEADERS as $name => $value) {
                $response->header($name, $value);
            }
            return $response->header('X-Seen', (string) $seen)->send('Hello, World!');
        case '/count':
            return $response->json(['pid' => getmypid(), 'served' => $served]);
        case '/settings':
            return $response->json(per_request_cost_settings());
    }
    return $response->status(404)->send('not found');
})->listen((int) (getenv('PAM_PORT') ?: 3000));
