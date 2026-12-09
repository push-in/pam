<?php
// up -> ps -> status -> reload -> stop -> ps -> delete on a sample application,
// through pamd (stopped at the end). Only PIDs and the port vary.
require __DIR__ . '/lib.php';

$port = free_port();
putenv("PAM_PORT={$port}");
chdir(__DIR__ . '/site');
try {
    pam($pam, 'up', 'app.php', '--name', 'demo', '--workers', '1');
    pam($pam, 'up', 'app.php', '--name', 'demo');
    pam($pam, 'ps');
    pam($pam, 'status', 'demo');
    echo 'http: ', @file_get_contents("http://127.0.0.1:{$port}/"), "\n\n";
    pam($pam, 'reload', 'demo');
    pam($pam, 'logs', 'demo', '--errors', '--json', '--query', 'never-logged');
    pam($pam, 'stop', 'demo');
    pam($pam, 'ps');
    pam($pam, 'status', 'demo');
    pam($pam, 'stop', 'demo', '--json');
    pam($pam, 'delete', 'demo');
    pam($pam, 'ps', '--json');
} finally {
    pam($pam, 'daemon', 'stop');
}
