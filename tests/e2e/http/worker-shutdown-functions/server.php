<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// register_shutdown_function() in the worker (ADR 0050, push-in/pam-team#1242):
// a function the bootstrap registered runs when the worker ends, as before; one
// a request registered runs when that request ends, and leaves the list.
$port = (int) (getenv('PAM_PORT') ?: 3000);
$dir = sys_get_temp_dir() . '/pam-e2e-shutdown-' . $port;
if (!is_dir($dir)) {
    mkdir($dir);
}
foreach (glob("$dir/*") ?: [] as $stale) {
    unlink($stale);
}
register_shutdown_function(static function () use ($dir): void {
    file_put_contents("$dir/boot", 'ran');
});
$bootDirectory = getcwd();
$otherDirectory = realpath(sys_get_temp_dir());
if ($bootDirectory === $otherDirectory) {
    throw new RuntimeException('the worker already runs in ' . $otherDirectory);
}

$mark = static function (string $name, string $content = 'ran') use ($dir): void {
    file_put_contents("$dir/$name", $content);
};
$id = static function (Request $request): string {
    $id = (string) $request->getQuery('id', '');
    if (preg_match('/^[a-z0-9-]{1,32}$/', $id) !== 1) {
        throw new InvalidArgumentException('id');
    }
    return $id;
};

Server::create(static function (Request $request, Response $response) use ($dir, $mark, $id, $bootDirectory, $otherDirectory): Response {
    switch ($request->path) {
        case '/register':
            // what the function captures is released with it
            $held = str_repeat('x', 64 * 1024);
            $name = $id($request);
            register_shutdown_function(static function (string $name) use ($mark, $held): void {
                $mark($name, (string) strlen($held));
            }, $name);
            return $response->json(['ran' => is_file("$dir/$name")]);
        case '/register-wait':
            $name = $id($request);
            register_shutdown_function($mark, $name);
            \Pam\Async\delay((int) $request->getQuery('ms', '500') / 1000);
            return $response->json(['ran' => is_file("$dir/$name")]);
        case '/ran':
            return $response->json(['ran' => is_file("$dir/" . $id($request))]);
        case '/content':
            $file = "$dir/" . $id($request);
            return $response->json(['content' => is_file($file) ? file_get_contents($file) : null]);
        case '/echo-check':
            return $response->json(['echo' => true]);
        case '/throw':
            // a function that throws is logged; the next one still runs
            register_shutdown_function(static function (): void {
                throw new RuntimeException('shutdown function failed on purpose');
            });
            register_shutdown_function($mark, 'after-throw');
            return $response->json(['registered' => true]);
        case '/nested':
            // what a shutdown function registers runs too, as under PHP-FPM
            register_shutdown_function(static function () use ($mark): void {
                register_shutdown_function($mark, 'nested');
            });
            return $response->json(['registered' => true]);
        case '/echo':
            // the response is sent: the output goes nowhere
            register_shutdown_function(static function (): void {
                echo 'LEAKED-SHUTDOWN-OUTPUT';
            });
            return $response->json(['registered' => true]);
        case '/cwd':
            // it runs before the request's state is put back
            chdir($otherDirectory);
            register_shutdown_function(static function () use ($mark): void {
                $mark('cwd', (string) getcwd());
            });
            return $response->json(['registered' => true]);
        case '/cwd-ran':
            $file = "$dir/cwd";
            return $response->json(['other' => is_file($file) && file_get_contents($file) === $otherDirectory]);
        case '/state':
            return $response->json([
                'boot_cwd' => getcwd() === $bootDirectory,
                'boot_ran' => is_file("$dir/boot"),
                'memory' => memory_get_usage(),
            ]);
    }
    return $response->status(404)->send('not found');
})->listen($port);
