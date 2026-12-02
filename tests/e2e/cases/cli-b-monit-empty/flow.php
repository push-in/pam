<?php
// monit, monit:history, dashboard and dashboard:status on an empty manager
// state (through pamd, which the flow stops at the end).
require __DIR__ . '/lib.php';

pam($pam, 'monit');
pam($pam, 'monit', '--json');
pam($pam, 'monit', '--help');
pam($pam, 'monit:history');
pam($pam, 'monit:history', '--record', '--json');
pam($pam, 'monit:history', '--help');
pam($pam, 'monit:history', '--limit', '0');
pam($pam, 'monit:history', '--limit', '121');
pam($pam, 'monit:history', 'ghost');
pam($pam, 'monit:history', 'a', 'b');
pam($pam, 'monit:history', 'bad/name');
pam($pam, 'dashboard:status');
pam($pam, 'dashboard:status', '--json');
pam($pam, 'dashboard:status', '--help');
pam($pam, 'dashboard', 'out/snap.html');
$html = (string) @file_get_contents(__DIR__ . '/out/snap.html');
echo 'snapshot mode=', decoct(fileperms(__DIR__ . '/out/snap.html') & 0777),
    ' empty=', var_export(str_contains($html, 'No managed applications yet'), true),
    ' summary=', var_export(str_contains($html, '<h1>No applications online</h1>'), true),
    ' bytes=', strlen($html), "\n\n";
pam($pam, 'dashboard', 'out/snap.html');
pam($pam, 'dashboard', 'out/snap.htm');
pam($pam, 'dashboard', '--output');
pam($pam, 'dashboard', '.html');
pam($pam, 'dashboard:stop');
pam($pam, 'daemon', 'stop');
