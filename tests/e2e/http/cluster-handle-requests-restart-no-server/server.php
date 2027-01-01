<?php

declare(strict_types=1);

// maxRequests: 3 starts the worker's PHP request again after 3 requests. The
// second run of this entrypoint returns without serving (the file beside it
// counts the runs): the worker cannot serve with that PHP. It answers what it
// holds with 503 and Retry-After, as after a fatal error, and a new worker
// process takes over. The first run of the new process waits 600 ms before it
// serves, so that requests reach the old worker in between.
$runs = __DIR__ . '/runs';
$run = (is_file($runs) ? (int) file_get_contents($runs) : 0) + 1;
file_put_contents($runs, (string) $run);
if ($run === 2) {
    return;
}
if ($run === 3) {
    usleep(600_000);
}
pam_handle_requests(static function () use ($run): void {
    echo $run, ' ', getmypid();
}, ['maxRequests' => 3]);
