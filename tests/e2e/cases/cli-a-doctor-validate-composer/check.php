<?php
// A report of pam 2.2.31 has the Composer that `pam composer` would run;
// --validate checks its fields, and still takes a report without it.
foreach (['report.json', 'inconsistent.json', 'report-2.2.30.json'] as $report) {
    $process = proc_open([PHP_BINARY, 'doctor', '--validate', $report], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    $code = proc_close($process);
    echo "{$report}: exit={$code}\n", $stdout, $stderr;
}
