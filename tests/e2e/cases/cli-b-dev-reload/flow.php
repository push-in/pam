<?php
// `pam dev` restarts its child when a watched file changes and ignores
// vendor/ and non-PHP files. The dev process is stopped by its own PID.
$pam = getenv('PAM_E2E_SELF') ?: PHP_BINARY;
putenv('PAM_DEV_EVENTS');

function boots(): array
{
    clearstatcache();
    return is_file('boots.log') ? file('boots.log', FILE_IGNORE_NEW_LINES) : [];
}

function waitForBoots(int $count): void
{
    for ($i = 0; $i < 200 && count(boots()) < $count; $i++) {
        usleep(50000);
    }
}

$dev = proc_open([$pam, 'dev', 'app/index.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', 'dev.out', 'w'], 2 => ['file', 'dev.err', 'w']], $pipes);
$pid = proc_get_status($dev)['pid'];
waitForBoots(1);
usleep(600000);

file_put_contents('app/vendor/package.php', "<?php // changed\n");
file_put_contents('app/notes.txt', "not watched\n");
usleep(1200000);
echo 'after ignored changes: ', count(boots()), " boot(s)\n";

file_put_contents('app/lib.php', "<?php const LIB_VERSION = 2;\n");
waitForBoots(2);
usleep(600000);
echo 'after lib.php change: ', count(boots()), " boot(s)\n";

posix_kill($pid, SIGINT);
$code = proc_close($dev);
echo implode("\n", boots()), "\n";
echo "dev exit={$code}\n";
echo "--- dev stdout\n", file_get_contents('dev.out');
echo "--- dev stderr\n", file_get_contents('dev.err');
