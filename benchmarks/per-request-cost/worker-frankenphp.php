<?php

declare(strict_types=1);

// The same app as app-pam.php in FrankenPHP's worker mode.

require __DIR__ . '/settings.php';

$served = 0;

$handler = static function () use (&$served): void {
    $served++;
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    switch ($path) {
        case '/':
            echo 'Hello, World!';
            return;
        case '/headers':
            $seen = count(getallheaders()) + count($_COOKIE);
            foreach (PER_REQUEST_COST_RESPONSE_HEADERS as $name => $value) {
                header("$name: $value");
            }
            header('X-Seen: ' . $seen);
            echo 'Hello, World!';
            return;
        case '/count':
            header('Content-Type: application/json');
            echo json_encode(['pid' => getmypid(), 'served' => $served]);
            return;
        case '/settings':
            header('Content-Type: application/json');
            echo json_encode(per_request_cost_settings());
            return;
    }
    http_response_code(404);
    echo 'not found';
};

// No gc_collect_cycles() between requests: app-pam.php does not run one either.
while (frankenphp_handle_request($handler)) {
}
