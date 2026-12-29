<?php

declare(strict_types=1);

// pam_handle_requests() (board #1471): what a script gets wrong fails at
// once, with no server started, and PAM_WORKER is not set outside pam start.
echo 'PAM_WORKER: ', var_export(getenv('PAM_WORKER'), true), "\n";

$attempts = [
    'unknown option' => ['maxRequest' => 5],
    'list option' => [5],
    'negative maxRequests' => ['maxRequests' => -1],
    'string maxRequests' => ['maxRequests' => '5'],
];
foreach ($attempts as $label => $options) {
    try {
        pam_handle_requests(static function (): void {}, $options);
        echo "{$label}: accepted\n";
    } catch (\ValueError $error) {
        echo "{$label}: ", $error::class, ': ', $error->getMessage(), "\n";
    }
}

putenv('PAM_PORT=70000');
try {
    pam_handle_requests(static function (): void {});
    echo "invalid PAM_PORT: accepted\n";
} catch (\InvalidArgumentException $error) {
    echo 'invalid PAM_PORT: ', $error->getMessage(), "\n";
}
