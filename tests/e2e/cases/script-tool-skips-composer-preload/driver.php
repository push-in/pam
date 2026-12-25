<?php
// The application script keeps the project's Composer autoload preloaded.
echo 'app: ', function_exists('Acme\Promise\resolve') ? 'preloaded' : 'not preloaded', "\n";

// The same tool as a phar, with and without the .phar extension.
@mkdir(__DIR__ . '/tools');
$phar = new Phar(__DIR__ . '/tools/tool.phar');
$phar->buildFromDirectory(__DIR__ . '/vendor/acme/tool');
// The stub token is split so this script is not taken for a phar itself.
$phar->setStub("<?php Phar::mapPhar('tool.phar'); require 'phar://tool.phar/bin/tool'; __HALT_" . "COMPILER(); ?>");
unset($phar);
copy(__DIR__ . '/tools/tool.phar', __DIR__ . '/tools/tool');
// An extensionless phar whose stub token straddles the first two reads of
// pam's phar check (64 KiB buffer, 64 KiB - 17 bytes per read).
$phar = new Phar(__DIR__ . '/tools/padded.phar');
$phar->buildFromDirectory(__DIR__ . '/vendor/acme/tool');
$head = "<?php Phar::mapPhar('padded.phar'); require 'phar://padded.phar/bin/tool'; /*";
$head .= str_repeat(' ', 65536 - 17 - 7 - strlen($head) - 3) . '*/ ';
$phar->setStub($head . "__HALT_" . "COMPILER(); ?>");
unset($phar);
rename(__DIR__ . '/tools/padded.phar', __DIR__ . '/tools/padded');
echo 'padded token offset: ', strpos((string) file_get_contents(__DIR__ . '/tools/padded'), '__HALT_' . 'COMPILER();'), "\n";

$runs = [
    'vendor/bin/tool' => [PHP_BINARY, 'vendor/bin/tool', '--parallel'],
    'vendor/acme/tool/bin/tool' => [PHP_BINARY, 'vendor/acme/tool/bin/tool'],
    'exec vendor/bin/tool' => [PHP_BINARY, 'exec', 'vendor/bin/tool', '--parallel'],
    'tools/tool.phar' => [PHP_BINARY, 'tools/tool.phar', '--parallel'],
    'tools/tool' => [PHP_BINARY, 'tools/tool', '--parallel'],
    'tools/padded' => [PHP_BINARY, 'tools/padded'],
];
foreach ($runs as $name => $command) {
    // `pam lint` sets PAM_EXEC_ISOLATED, which reaches the main process only.
    $environment = getenv();
    if (str_starts_with($name, 'exec ')) {
        $environment['PAM_EXEC_ISOLATED'] = '1';
    }
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__, $environment);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $status = proc_close($process);
    echo "== pam $name (exit $status)\n", $output;
}
