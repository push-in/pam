<?php

declare(strict_types=1);

use Pam\Http\Server;

/**
 * Large bodies printed by a native handler without flush() (board #1482):
 * readfile(), fpassthru() and Symfony BinaryFileResponse's fwrite() loop on
 * php://output stream in chunks instead of growing in memory, and small
 * bodies keep their content-length. /peak reports the PHP heap peak of the
 * previous request.
 */
$file = (string) getenv('PAM_TEST_FILE');
$small = (string) getenv('PAM_TEST_SMALL_FILE');
$replaceable = (string) getenv('PAM_TEST_REPLACEABLE_FILE');
$peak = 0;

Server::createNative(static function () use ($file, $small, $replaceable, &$peak): void {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if ($path === '/peak') {
        echo $peak;
        return;
    }
    memory_reset_peak_usage();
    switch ($path) {
        case '/readfile':
            header('Content-Type: application/octet-stream');
            readfile($file);
            break;
        case '/fpassthru':
            $handle = fopen($file, 'rb');
            fseek($handle, 1);
            fpassthru($handle);
            fclose($handle);
            break;
        case '/fwrite-loop':
            // What BinaryFileResponse::sendContent() does, 16 KiB at a time.
            $out = fopen('php://output', 'wb');
            $in = fopen($file, 'rb');
            while (!feof($in)) {
                $data = fread($in, 16 * 1024);
                if ($data === false || $data === '') {
                    break;
                }
                fwrite($out, $data);
            }
            fclose($in);
            fclose($out);
            break;
        case '/echo-loop':
            // A body printed with plain echo, 1 MiB at a time.
            $in = fopen($file, 'rb');
            while (($data = fread($in, 1 << 20)) !== false && $data !== '') {
                echo $data;
            }
            fclose($in);
            break;
        case '/prefix-readfile':
            echo "prefix\n";
            header('X-Before: 1');
            readfile($file);
            break;
        case '/readfile-replaceable':
            readfile($replaceable);
            break;
        case '/fpassthru-replaceable':
            $handle = fopen($replaceable, 'rb');
            fpassthru($handle);
            fclose($handle);
            break;
        case '/replace':
            // an upload that replaces the file being downloaded: rewritten in place
            file_put_contents($replaceable, 'tiny');
            echo 'replaced';
            break;
        case '/slow':
            \Pam\Async\delay(1.0);
            echo 'slow done';
            break;
        case '/small-echo':
            echo str_repeat('a', 100 * 1024);
            header('X-Late: 1');
            break;
        case '/small-readfile':
            readfile($small);
            header('X-Late: 1');
            break;
        case '/medium-echo':
            for ($i = 0; $i < 32; ++$i) {
                echo str_repeat('m', 64 * 1024);
            }
            break;
        default:
            echo 'ok';
    }
    $peak = memory_get_peak_usage();
})->listen((int) getenv('PAM_TEST_PORT'));
