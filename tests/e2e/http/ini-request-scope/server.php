<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// Changed by the bootstrap: requests must find this value, not php.ini's.
ini_set('precision', '12');

$port = (int) (getenv('PAM_PORT') ?: 3000);
// What ends with the request that changed it (ADR 0055): the time limit of
// set_time_limit()...
$settings = static fn (): array => [
    ini_get('max_execution_time'),
    // ...and, though they are not directives, what PHP-FPM also resets when a
    // request ends (#1219), but PHP-FPM also resets them when a request ends (#1219)
    date_default_timezone_get(),
    setlocale(LC_ALL, '0'),
    mb_internal_encoding(),
    // mbstring state without a directive (#1223)
    mb_detect_order(),
    function_exists('mb_regex_encoding') ? mb_regex_encoding() : null,
    mb_substitute_character(),
    mb_http_output(),
];
$boot = $settings();
// The other directives stay in the worker, as in FrankenPHP's (#1495).
$worker = static fn (): array => [
    ini_get('precision'),
    ini_get('memory_limit'),
    ini_get('include_path'),
    error_reporting(),
    ini_get('date.timezone'),
];
$workerBoot = $worker();
$show = static fn (Response $response): Response => $response->json([
    'boot' => $settings() === $boot,
    'limit' => ini_get('max_execution_time'),
    'precision' => ini_get('precision'),
]);

// A long-lived service built by the first request that needs it, which sets a
// directive once, as Symfony's NativeFileSessionHandler does with
// session.save_path: the later requests find it still set.
final class LazySessionPath
{
    public function __construct()
    {
        ini_set('session.save_path', sys_get_temp_dir() . '/pam-e2e-1495');
    }
}
$lazy = null;
$state = static fn (Response $response): Response => $response->json([
    'boot' => $settings() === $boot,
    'timezone' => date_default_timezone_get(),
]);
// A LC_CTYPE other than the boot one: C where boot has C.UTF-8 (Linux), a UTF-8 one where boot has C.
$otherCtype = (static function (): string {
    $boot = setlocale(LC_CTYPE, '0');
    foreach (['C', 'C.UTF-8', 'en_US.UTF-8'] as $candidate) {
        if ($candidate !== $boot && setlocale(LC_CTYPE, $candidate) === $candidate) {
            setlocale(LC_CTYPE, $boot);
            return $candidate;
        }
    }
    throw new RuntimeException('no LC_CTYPE other than ' . $boot);
})();

Server::create(static function (Request $request, Response $response) use ($show, $state, $settings, $boot, $otherCtype, $worker, $workerBoot, &$lazy): Response {
    switch ($request->path) {
        case '/show':
            return $show($response);
        case '/set':
            set_time_limit(2);
            ini_set('precision', '3');
            ini_set('memory_limit', '64M');
            set_include_path('/nonexistent');
            error_reporting(E_ERROR);
            return $show($response);
        case '/burn':
            // 0.7 s of CPU time: what a leaked set_time_limit() timer counts
            $start = getrusage();
            $used = static function () use ($start): float {
                $now = getrusage();
                return ($now['ru_utime.tv_sec'] - $start['ru_utime.tv_sec'])
                    + ($now['ru_utime.tv_usec'] - $start['ru_utime.tv_usec']) / 1e6
                    + ($now['ru_stime.tv_sec'] - $start['ru_stime.tv_sec'])
                    + ($now['ru_stime.tv_usec'] - $start['ru_stime.tv_usec']) / 1e6;
            };
            $spins = 0;
            while ($used() < 0.7) {
                $spins++;
            }
            return $show($response);
        case '/worker':
            // the directives that stay in the worker, compared with its boot
            return $response->json(['same' => $worker() === $workerBoot, 'precision' => ini_get('precision')]);
        case '/restore-worker':
            // an application that changed a worker setting sets it back itself
            [$precision, $memory, $includePath, $level, $zone] = $workerBoot;
            ini_set('date.timezone', (string) $zone);
            ini_set('precision', (string) $precision);
            ini_set('memory_limit', (string) $memory);
            set_include_path((string) $includePath);
            error_reporting($level);
            return $response->json(['same' => $worker() === $workerBoot, 'precision' => ini_get('precision')]);
        case '/lazy':
            $lazy ??= new LazySessionPath();
            return $response->json(['save_path' => basename((string) ini_get('session.save_path'))]);
        case '/ini-restore':
            ini_restore('precision');
            return $show($response);
        case '/state':
            return $state($response);
        case '/set-timezone':
            date_default_timezone_set('Asia/Tokyo');
            return $state($response);
        case '/set-locale':
            setlocale(LC_ALL, 'C');
            setlocale(LC_CTYPE, $otherCtype);
            return $response->json(['boot' => $settings() === $boot]);
        case '/set-encoding':
            mb_internal_encoding('ISO-8859-1');
            return $response->json(['boot' => $settings() === $boot, 'encoding' => mb_internal_encoding()]);
        case '/set-mb':
            mb_detect_order(['ASCII']);
            if (function_exists('mb_regex_encoding')) {
                mb_regex_encoding('ISO-8859-1');
            }
            mb_substitute_character('none');
            mb_http_output('ISO-8859-1');
            return $response->json([
                'boot' => $settings() === $boot,
                'mb' => [implode(',', mb_detect_order()), mb_substitute_character(), mb_http_output()],
            ]);
        case '/mb':
            return $response->json(['boot' => $settings() === $boot, 'order' => implode(',', mb_detect_order())]);
        case '/mb-wait':
            mb_detect_order(['ASCII']);
            \Pam\Async\delay((int) $request->getQuery('ms', '500') / 1000);
            return $response->json(['boot' => $settings() === $boot, 'order' => implode(',', mb_detect_order())]);
        case '/ini-timezone':
            // date.timezone applies again once date_default_timezone_set() is forgotten
            ini_set('date.timezone', 'Europe/Lisbon');
            return $state($response);
        case '/timezone-wait':
            date_default_timezone_set('Asia/Tokyo');
            \Pam\Async\delay((int) $request->getQuery('ms', '500') / 1000);
            return $state($response);
        case '/limit-wait':
            // set a time limit, then stay suspended while other requests run
            set_time_limit((int) $request->getQuery('seconds', '40'));
            \Pam\Async\delay((int) $request->getQuery('ms', '500') / 1000);
            return $show($response);
    }
    return $response->status(404)->send('not found');
})->listen($port);
