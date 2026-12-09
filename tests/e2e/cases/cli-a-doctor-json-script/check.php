<?php
// Runs `pam doctor --json <target>` and prints the envelope without the
// free-form diagnostics text (it names host tools found on PATH).
$target = $argv[1];
$process = proc_open([PHP_BINARY, 'doctor', '--json', $target], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
$code = proc_close($process);
$report = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
$report['diagnostics'] = $report['diagnostics'] === '' ? '' : '<diagnostics>';
// So does the Composer that `pam composer` would run: keep only that it is there.
$report['composer'] = is_array($report['composer'] ?? null) ? '<composer>' : ($report['composer'] ?? '<absent>');
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
echo "exit={$code} stderr=", strlen($stderr), "\n";
