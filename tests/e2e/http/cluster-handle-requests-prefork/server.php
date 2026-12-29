<?php

declare(strict_types=1);

// pam_handle_requests() in a post-boot zygote (two workers, the default
// PAM_PREFORK_BOOT): the entrypoint runs once, in the zygote, and every
// forked worker serves the handler it registered (board #1471).
$boot = getenv('PAM_WORKER') . ' ' . getmypid();

pam_handle_requests(static function () use ($boot): void {
    static $served = 0;
    $served++;
    echo $served, ' ', getmypid(), ' ', \Pam\Fork::isForkedWorker() ? 'forked' : 'booted', ' boot=', $boot;
});

exit(0);
