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
            '/keeps-mode' => (static function () use ($response, $directory): Response {
                // rename() swaps the inode: the replaced file keeps its permission bits (board #652).
                mkdir($directory);
                $modes = [];
                foreach (['secret' => 0600, 'group' => 0640, 'setuid' => 04755] as $name => $mode) {
                    $path = "{$directory}/{$name}";
                    file_put_contents($path, 'old');
                    chmod($path, $mode);
                    File::write($path, 'new');
                    clearstatcache();
                    $modes[$name] = sprintf('%o', fileperms($path) & 07777);
                }
                $previous = umask(0077);
                try {
                    File::write("{$directory}/new-private", 'new');
                } finally {
                    umask($previous);
                }
                File::write("{$directory}/new", 'new');
                clearstatcache();
                $modes['new-private'] = sprintf('%o', fileperms("{$directory}/new-private") & 07777);
                $modes['new-follows-umask'] = (fileperms("{$directory}/new") & 07777) === (0666 & ~$previous);
                $modes['contents'] = file_get_contents("{$directory}/secret");
                return $response->json($modes);
            })(),
            '/read-missing' => $response->json(['data' => File::read('/nonexistent-pam-e2e/file.txt')]),
            '/write-missing' => $response->json(['bytes' => File::write('/nonexistent-pam-e2e/file.txt', 'x', atomic: false)]),
            '/write-missing-atomic' => $response->json(['bytes' => File::write('/nonexistent-pam-e2e/file.txt', 'x')]),
            '/read-directory' => $response->json(['data' => File::read('/')]),
            // The same exception class as the blocking fallback (board #944,
            // cases/script-file-fallback).
            '/failure-classes' => $response->json(array_map(static function (\Closure $operation): string {
                try {
                    $operation();
                    return 'returned';
                } catch (\Throwable $error) {
                    return $error::class;
                }
            }, [
                'read-directory' => static fn () => File::read('/'),
                'read-missing' => static fn () => File::read('/nonexistent-pam-e2e/file.txt'),
                'write-missing' => static fn () => File::write('/nonexistent-pam-e2e/file.txt', 'x', atomic: false),
                'write-directory' => static fn () => File::write('/', 'x', atomic: false),
            ])),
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
