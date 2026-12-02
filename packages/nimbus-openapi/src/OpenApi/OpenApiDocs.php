<?php

declare(strict_types=1);

namespace Nimbus\OpenApi;

use Nimbus\App;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * `GET {path}/openapi.json` (the document, generated on the first request) and `GET {path}`
 * (a Scalar API reference page). Replaces `App::docs()` of Nimbus 0.7.
 */
final class OpenApiDocs
{
    private function __construct()
    {
    }

    public static function register(App $app, string $path = '/docs', string $title = 'Nimbus API', string $version = '1.0.0'): void
    {
        $path = '/' . trim($path, '/');
        $document = null;
        $app->get($path . '/openapi.json', static function (Request $request, Response $response) use (&$document, $app, $title, $version): Response {
            $document ??= OpenApiGenerator::forApp($app, $title, $version)->toJson();
            return $response->header('content-type', 'application/json')->send($document);
        });
        $html = '<!doctype html><html><head><meta charset="utf-8"><title>' . htmlspecialchars($title) . '</title>'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"></head><body>'
            . '<script id="api-reference" data-url="' . htmlspecialchars($path . '/openapi.json') . '"></script>'
            . '<script src="https://cdn.jsdelivr.net/npm/@scalar/api-reference"></script></body></html>';
        $app->get($path, static fn (Request $request, Response $response): Response => $response
            ->header('content-type', 'text/html; charset=utf-8')
            ->send($html));
    }
}
