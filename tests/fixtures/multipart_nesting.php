<?php

declare(strict_types=1);

require_once __DIR__ . '/../../compat/composer-smoke/vendor/autoload.php';

use Pam\Http\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Multipart field nesting (board #1406), malformed file field names
 * (board #1417), base names and empty inputs (board #1424), and file
 * limits and types (boards #1432, #1434): what
 * $_FILES, the PSR uploaded files and $_POST hold for a request, with the
 * worker's PID and the peak memory the request reached.
 */
function depth(mixed $value): int
{
    $levels = 0;
    while (is_array($value) && $value !== []) {
        $value = $value[array_key_first($value)];
        ++$levels;
    }
    return $levels;
}

function upload_names(mixed $value, string $prefix = ''): array
{
    if ($value instanceof UploadedFileInterface) {
        return [$prefix => $value->getClientFilename()];
    }
    $names = [];
    foreach (is_array($value) ? $value : [] as $key => $child) {
        $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
        // Deep trees are summarized by their depth.
        if (is_array($child) && depth($child) > 3) {
            $names[$name] = 'depth ' . depth($child);
            continue;
        }
        $names += upload_names($child, $name);
    }
    return $names;
}

\Pam\Internal\Runtime::registerPsrHandler(static function (ServerRequestInterface $request): ResponseInterface {
    $path = $request->getUri()->getPath();
    if ($path === '/slow') {
        \Pam\Async\delay(1.0);
        return new Response(200, [], 'slow');
    }
    if ($path === '/reset') {
        memory_reset_peak_usage();
        return new Response(200, [], (string) getmypid());
    }
    $files = [];
    $meta = [];
    foreach ($_FILES as $field => $file) {
        $files[$field] = is_array($file['name']) ? 'depth ' . depth($file['name']) : $file['name'];
        if (!is_array($file['name'])) {
            $meta[$field] = [
                'name' => $file['name'],
                'type' => $file['type'],
                'error' => $file['error'],
                'size' => $file['size'],
                'tmp_name' => $file['tmp_name'] === '' ? '' : 'set',
            ];
        }
    }
    $body = json_encode([
        'pid' => getmypid(),
        'peak' => memory_get_peak_usage(),
        'files' => (object) $files,
        'meta' => (object) $meta,
        'uploads' => (object) upload_names($request->getUploadedFiles()),
        'types' => (object) array_map(
            static fn (UploadedFileInterface $file): ?string => $file->getClientMediaType(),
            array_filter($request->getUploadedFiles(), static fn (mixed $file): bool => $file instanceof UploadedFileInterface),
        ),
        'post' => (object) array_map(static fn (mixed $value): string => is_array($value) ? 'depth ' . depth($value) : (string) $value, $_POST),
    ], JSON_THROW_ON_ERROR);
    return new Response(200, ['Content-Type' => 'application/json'], $body);
});

\Pam\Http\Server::create(static fn ($request, $response) => $response->send('unused'))
    ->listen((int) getenv('PAM_TEST_PORT'), '127.0.0.1');
