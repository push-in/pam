<?php

declare(strict_types=1);

// A front controller served by pam_handle_requests() (board #1471, ADR 0054):
// the address comes from pam start (PAM_PORT here, --listen in check.sh), and
// the exit() after the registration, as vendor/autoload_runtime.php does with
// exit($runner->run()), does not stop the worker.
$boot = getenv('PAM_WORKER');

pam_handle_requests(static function () use ($boot): void {
    static $served = 0;
    $served++;
    switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
        case '/count':
            echo $served, ' ', getmypid();
            return;
        case '/env':
            echo 'boot=', var_export($boot, true), ' request=', var_export(getenv('PAM_WORKER'), true);
            return;
        case '/again':
            try {
                pam_handle_requests(static function (): void {});
                echo 'registered again';
            } catch (\LogicException $error) {
                http_response_code(409);
                echo $error->getMessage();
            }
            return;
        default:
            header('Content-Type: text/plain');
            echo 'hello ', $_GET['name'] ?? 'world';
    }
});

exit(0);
