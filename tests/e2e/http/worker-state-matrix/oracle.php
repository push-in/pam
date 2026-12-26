<?php

declare(strict_types=1);

// Router for `php -S`, which runs one PHP request per HTTP request: what every
// probe reads there is the oracle the worker is compared with (check.sh).
require __DIR__ . '/probes.php';

[$status, $body] = matrix_dispatch((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
http_response_code($status);
header('Content-Type: application/json');
echo $body;
