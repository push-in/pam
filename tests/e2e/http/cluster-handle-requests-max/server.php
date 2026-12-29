<?php

declare(strict_types=1);

// maxRequests: 5 recycles the worker after five requests, make-before-break,
// like --max-requests (board #1471); without it the default --max-requests
// (10 000 000) would keep one PID for the whole case.
pam_handle_requests(static function (): void {
    static $served = 0;
    $served++;
    echo $served, ' ', getmypid();
}, ['maxRequests' => 5]);
