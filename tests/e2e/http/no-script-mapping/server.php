<?php

declare(strict_types=1);

// PAM runs only the entry script given on the command line: a request path never
// selects a PHP file to execute (unlike a FastCGI document root, where an upload
// named `x.php.jpg` or a path like `/x.jpg/.php` could reach the PHP handler).
// Every `*.php` and `*.php.jpg` file in this case writes a marker if it ever runs.

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): mixed {
    if ($request->path === '/upload') {
        $files = [];
        foreach ($_FILES as $field => $file) {
            $temporary = (string) $file['tmp_name'];
            $files[$field] = [
                'name' => $file['name'],
                // The temporary file is outside the project and keeps no part of the client name.
                'outside_project' => !str_starts_with($temporary, __DIR__ . '/'),
                'keeps_client_name' => str_contains(basename($temporary), 'shell'),
            ];
        }
        return $response->json($files);
    }
    return $response->send('entry ' . $request->path);
})->listen($port);
