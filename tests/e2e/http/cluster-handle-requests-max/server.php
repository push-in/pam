<?php

declare(strict_types=1);

// maxRequests: 5 starts the worker's PHP request again after five requests,
// in the same process (with PAM_RESTART_IN_PLACE=0, a new worker process,
// make-before-break). The default --max-requests (10 000 000) never applies
// within the case.
pam_handle_requests(static function (): void {
    static $served = 0;
    $served++;
    echo $served, ' ', getmypid();
}, ['maxRequests' => 5]);
