<?php

declare(strict_types=1);

use Pam\Filesystem\File;
use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

Server::create(static function (Request $request, Response $response): Response {
    $directory = sys_get_temp_dir() . '/pam-e2e-ops-' . getmypid() . '-' . bin2hex(random_bytes(6));
    try {
        return match ($request->path) {
            '/round-trip' => (static function () use ($response, $directory): Response {
                mkdir($directory);
                $path = $directory . '/data.bin';
                $payload = "hello\n" . str_repeat("\x00\xff", 1000) . "\"quoted\"";
                $atomic = File::write($path, $payload);
                $first = File::read($path);
                $plain = File::write($path, 'replaced', atomic: false);
                $second = File::read($path);
                $empty = File::write($path, '');
                $third = File::read($path);
                $leftovers = array_values(array_diff(scandir($directory), ['.', '..', 'data.bin']));
                return $response->json([
                    'atomic' => $atomic,
                    'first' => $first === $payload,
                    'plain' => $plain,
                    'second' => $second,
                    'empty' => $empty,
                    'third' => $third,
                    'leftovers' => $leftovers,
                ]);
            })(),
            '/read-missing' => $response->json(['data' => File::read('/nonexistent-pam-e2e/file.txt')]),
            '/write-missing' => $response->json(['bytes' => File::write('/nonexistent-pam-e2e/file.txt', 'x', atomic: false)]),
            '/write-missing-atomic' => $response->json(['bytes' => File::write('/nonexistent-pam-e2e/file.txt', 'x')]),
            '/read-directory' => $response->json(['data' => File::read('/')]),
            default => $response->status(404)->send('not found'),
        };
    } catch (\Throwable $error) {
        $message = preg_replace('#\.file\.txt\.pam-[0-9-]+#', '.file.txt.pam-<ID>', $error->getMessage());
        return $response->status(500)->json(['error' => $message]);
    } finally {
        if (is_dir($directory)) {
            foreach (array_diff(scandir($directory), ['.', '..']) as $entry) {
                unlink($directory . '/' . $entry);
            }
            rmdir($directory);
        }
    }
})->listen($port);
