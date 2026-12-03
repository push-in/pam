<?php
// `--help` of the release commands: Rust ran them through pamd, which parsed
// `--help` as an argument (no focused page). pamd is stopped at the end.
require __DIR__ . '/lib.php';

try {
    pam($pam, 'traffic:set', '--help');
    pam($pam, 'traffic:status', '--help');
    pam($pam, 'deploy', '--help');
    pam($pam, 'rollback', '--help');
} finally {
    pam($pam, 'daemon', 'stop');
}
