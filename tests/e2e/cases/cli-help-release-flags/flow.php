<?php
// `--help` of the release commands shows their focused page and starts no
// pamd (Rust ran them through pamd, which parsed `--help` as an argument):
// the closing `daemon stop` finds none.
require __DIR__ . '/lib.php';

try {
    pam($pam, 'traffic:set', '--help');
    pam($pam, 'traffic:status', '--help');
    pam($pam, 'deploy', '--help');
    pam($pam, 'rollback', '--help');
} finally {
    pam($pam, 'daemon', 'stop');
}
