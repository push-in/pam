<?php

declare(strict_types=1);

namespace Nimbus\Admin;

use Pam\Http\Request;
use Pam\Http\Response;

/**
 * @internal Serves the pre-built Vue application of `resources/dist`: `index.html` for every
 * screen (pointed at the panel's prefix) and the hashed files of `assets/`. Files are read once
 * per worker; gzip copies are made once, for clients that accept them.
 */
final class AdminShell
{
    public const string DIST = __DIR__ . '/../../resources/dist';

    private const array TYPES = [
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
        'json' => 'application/json',
    ];

    /** @var array<string, string>|null Asset file name => absolute path, listed once. */
    private static ?array $files = null;

    /** @var array<string, string> */
    private static array $contents = [];

    /** @var array<string, string> */
    private static array $gzipped = [];

    private static ?string $template = null;

    private ?string $page = null;

    private string $pageTitle = '';

    public function __construct(private readonly AdminPanel $panel)
    {
    }

    public function page(Response $response): Response
    {
        $title = $this->panel->displayTitle();
        if ($this->page === null || $this->pageTitle !== $title) {
            $this->page = $this->render($title);
            $this->pageTitle = $title;
        }
        return $response->header('content-type', 'text/html; charset=utf-8')->send($this->page);
    }

    public function asset(Request $request, Response $response): Response
    {
        $file = (string) $request->route('file');
        $path = self::files()[$file] ?? null;
        $type = self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        if ($path === null || $type === null) {
            return $response->status(404)
                ->header('content-type', 'text/plain; charset=utf-8')
                ->header('x-content-type-options', 'nosniff')
                ->send('Not found.');
        }
        $body = self::$contents[$file] ??= (string) file_get_contents($path);
        $response = $response
            ->header('content-type', $type)
            ->header('cache-control', 'public, max-age=31536000, immutable')
            ->header('x-content-type-options', 'nosniff')
            ->header('vary', 'accept-encoding');
        if (self::acceptsGzip($request) && in_array($type, [self::TYPES['js'], self::TYPES['css'], self::TYPES['svg'], self::TYPES['json']], true) && function_exists('gzencode')) {
            $compressed = self::$gzipped[$file] ??= (string) gzencode($body, 9);
            if ($compressed !== '' && strlen($compressed) < strlen($body)) {
                return $response->header('content-encoding', 'gzip')->send($compressed);
            }
        }
        return $response->send($body);
    }

    private function render(string $title): string
    {
        $template = self::$template ??= is_file(self::DIST . '/index.html') ? (string) file_get_contents(self::DIST . '/index.html') : '';
        if ($template === '') {
            throw new \LogicException('The admin UI is not built: run `npm ci && npm run build` in packages/nimbus-admin/ui.');
        }
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $base = $this->panel->prefix;
        return strtr($template, [
            '"./assets/' => '"' . $escape($base) . '/assets/',
            'data-base="/admin"' => 'data-base="' . $escape($base) . '"',
            'data-api="/admin/api"' => 'data-api="' . $escape($this->panel->url('api')) . '"',
            '<title>Admin</title>' => '<title>' . $escape($title) . '</title>',
            '<html lang="en">' => '<html lang="' . $escape($this->panel->text('lang')) . '">',
        ]);
    }

    /** @return array<string, string> */
    private static function files(): array
    {
        if (self::$files === null) {
            self::$files = [];
            $directory = self::DIST . '/assets';
            foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $name) {
                if ($name[0] !== '.' && is_file($directory . '/' . $name)) {
                    self::$files[$name] = $directory . '/' . $name;
                }
            }
        }
        return self::$files;
    }

    private static function acceptsGzip(Request $request): bool
    {
        foreach (explode(',', strtolower($request->getHeader('accept-encoding') ?? '')) as $coding) {
            $parts = explode(';', $coding);
            if (trim($parts[0]) === 'gzip') {
                return preg_match('/q\s*=\s*0(\.0*)?\s*$/', $parts[1] ?? '') !== 1;
            }
        }
        return false;
    }
}
