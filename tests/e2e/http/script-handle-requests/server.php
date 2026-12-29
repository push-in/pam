<?php

declare(strict_types=1);

// `pam server.php` (and `pam dev`) serves pam_handle_requests() too: on
// PAM_PORT, without PAM_WORKER, and without a supervisor to recycle it, so
// maxRequests does not stop the server (board #1471). The old explicit form,
// createNative()->listen($port), is covered by the other native cases.
pam_handle_requests(static function (): void {
    static $served = 0;
    $served++;
    echo $served, ' ', var_export(getenv('PAM_WORKER'), true);
}, ['maxRequests' => 2]);
