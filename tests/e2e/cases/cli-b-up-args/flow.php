<?php
// Argument errors of the daemon-managed commands (pamd starts first, as in
// the Rust CLI; the flow stops it at the end). `--help` shows the command's
// page before any of that.
require __DIR__ . '/lib.php';

pam($pam, 'up', '--help');
pam($pam, 'up', '--workers', '0');
pam($pam, 'up', '--workers');
pam($pam, 'up', '--task-workers', 'many');
pam($pam, 'up', '--log-retain', '101');
pam($pam, 'up', '--health-check-url', 'http://10.0.0.1:80/');
pam($pam, 'up', '--memory-warning-bytes', '10', '--memory-max-bytes', '5');
pam($pam, 'up', '--name', '../escape');
pam($pam, 'up', 'a.php', 'b.php');
pam($pam, 'ps', '--help');
pam($pam, 'status');
pam($pam, 'status', 'ghost');
pam($pam, 'stop', 'ghost', 'extra');
pam($pam, 'scale', 'ghost', '0');
pam($pam, 'logs', 'ghost', '--bogus');
pam($pam, 'daemon', 'restart');
pam($pam, 'daemon', 'stop');
