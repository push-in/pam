<?php
// ps on an empty manager state (through pamd, which the flow stops at the end).
require __DIR__ . '/lib.php';

pam($pam, 'ps');
pam($pam, 'ps', '--json');
pam($pam, 'daemon', 'status');
pam($pam, 'save');
pam($pam, 'resurrect', '--json');
pam($pam, 'daemon', 'stop');
pam($pam, 'daemon', 'status');
