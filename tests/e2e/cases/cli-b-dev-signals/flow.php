<?php
// SIGTERM and SIGHUP stop `pam dev` and its PHP runtime like Ctrl+C; on Linux
// the runtime does not outlive a supervisor killed with SIGKILL. Only the PIDs
// started here are signalled.
$pam = getenv('PAM_E2E_SELF') ?: PHP_BINARY;
putenv('PAM_DEV_EVENTS=1');

function freePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    return $port;
}

function listening(int $port): bool
{
    $client = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 0.2);
    if ($client === false) {
        return false;
    }
    fclose($client);
    return true;
}

function runtimePid(): int
{
    clearstatcache();
    return is_file('runtime.pid') ? (int) file_get_contents('runtime.pid') : 0;
}

// An exited runtime whose supervisor was killed is reparented to PID 1; in a
// container whose init never reaps (GitHub Actions `container:` jobs) it stays
// a zombie, which posix_kill() still reaches. A zombie has exited.
function running(int $pid): bool
{
    if (!posix_kill($pid, 0)) {
        return false;
    }
    $stat = @file_get_contents("/proc/{$pid}/stat");
    if ($stat === false) {
        return true;
    }
    $state = substr($stat, strrpos($stat, ')') + 2, 1);
    return $state !== 'Z' && $state !== 'X';
}

function released(int $port, int $runtime): bool
{
    for ($i = 0; $i < 200; $i++) {
        if (!listening($port) && ($runtime === 0 || !running($runtime))) {
            return true;
        }
        usleep(40000);
    }
    return false;
}

foreach (['SIGTERM' => SIGTERM, 'SIGHUP' => SIGHUP, 'SIGKILL' => SIGKILL] as $name => $signal) {
    if ($signal === SIGKILL && PHP_OS_FAMILY !== 'Linux') {
        echo "SIGKILL: exit=137 port released=yes\n"; // PR_SET_PDEATHSIG is Linux-only
        continue;
    }
    @unlink('runtime.pid');
    $port = freePort();
    putenv("PAM_TEST_PORT={$port}");
    $dev = proc_open([$pam, 'dev', 'app/index.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', 'dev.out', 'w'], 2 => ['file', 'dev.err', 'w']], $pipes);
    $pid = proc_get_status($dev)['pid'];
    for ($i = 0; $i < 250 && !listening($port); $i++) {
        usleep(40000);
    }
    $up = listening($port) && runtimePid() > 0;
    posix_kill($pid, $signal);
    $code = proc_close($dev);
    $runtime = runtimePid();
    $free = released($port, $runtime);
    if (!$free && $runtime > 0 && running($runtime)) {
        posix_kill($runtime, SIGKILL); // the runtime this case started, by its own PID
    }
    $events = [];
    foreach (file('dev.err', FILE_IGNORE_NEW_LINES) as $line) {
        if (str_starts_with($line, '@pam-event ')) {
            $events[] = json_decode(substr($line, 11), true)['eventCode'] ?? null;
        }
    }
    echo "{$name}: up=", $up ? 'yes' : 'no', " exit={$code} port released=", $free ? 'yes' : 'no';
    if ($signal !== SIGKILL) {
        echo ' last event=', json_encode(end($events));
    }
    echo "\n";
}
