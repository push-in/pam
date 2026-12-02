<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);
$uploads = sys_get_temp_dir();
@mkdir($uploads, 0700, true);
@mkdir(__DIR__ . '/moved', 0700, true);

/** Temporary upload files currently on disk (PAM's php-pam-* and PHP's php*). */
function temporary_files(string $directory): array
{
    return array_values(array_filter(scandir($directory) ?: [], static fn (string $name): bool => str_starts_with($name, 'php')));
}

function describe_files(array $files): array
{
    $out = [];
    foreach ($files as $field => $file) {
        if (is_array($file['name'])) {
            foreach (array_keys($file['name']) as $index) {
                $out[$field][$index] = describe_one(array_combine(array_keys($file), array_column($file, $index)));
            }
            continue;
        }
        $out[$field] = describe_one($file);
    }
    return $out;
}

function describe_one(array $file): array
{
    $tmp = $file['tmp_name'];
    return [
        'name' => $file['name'],
        'type' => $file['type'],
        'size' => $file['size'],
        'error' => $file['error'],
        'uploaded' => $tmp !== '' && is_uploaded_file($tmp),
        'sha1' => $tmp !== '' && is_file($tmp) ? sha1_file($tmp) : null,
    ];
}

function json_reply(Response $response, mixed $value): Response
{
    return $response->header('content-type', 'application/json')
        ->send(json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

Server::create(static function (Request $request, Response $response) use ($uploads): mixed {
    return match ($request->path) {
        '/upload' => json_reply($response, [
            'post' => $_POST,
            'files' => describe_files($_FILES),
            'body' => $request->body(),
        ]),
        '/move' => (static function () use ($response): Response {
            $file = $_FILES['doc'] ?? null;
            $target = __DIR__ . '/moved/kept.bin';
            $moved = $file !== null && move_uploaded_file($file['tmp_name'], $target);
            return json_reply($response, ['moved' => $moved, 'size' => $moved ? filesize($target) : null]);
        })(),
        '/temporary' => json_reply($response, ['files' => temporary_files($uploads)]),
        default => $response->status(404)->send('not found: ' . $request->path),
    };
})->listen($port);
