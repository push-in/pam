<?php

declare(strict_types=1);

// maxRequests: 1 starts the worker's PHP request again after every request:
// check.sh makes a thousand restarts and compares the worker's memory.
$boot = str_repeat('x', 1 << 20); // a megabyte the entrypoint allocates every time

pam_handle_requests(static function () use ($boot): void {
    static $kept = [];
    $kept[] = str_repeat('y', 64 << 10); // and 64 KiB a request keeps in a static
    echo getmypid(), ' ', strlen($boot);
}, ['maxRequests' => 1]);
