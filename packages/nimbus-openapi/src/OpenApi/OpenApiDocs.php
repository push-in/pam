<?php

declare(strict_types=1);

namespace Nimbus\OpenApi;

use Nimbus\App;
use Nimbus\Route;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * `GET {path}/openapi.json` (the document, generated on the first request) and `GET {path}`
 * (a Scalar API reference page). Replaces `App::docs()` of Nimbus 0.7.
 *
 * The page runs on the application's origin, so it loads one exact build of Scalar, checked by
 * the browser against its SHA-384 (subresource integrity), under a Content-Security-Policy that
 * allows that script only. Neither route is part of the generated document.
 */
final class OpenApiDocs
{
    /** The Scalar API reference build the page loads. */
    public const string SCALAR_VERSION = '1.87.1';

    public const string SCALAR_URL = 'https://cdn.jsdelivr.net/npm/@scalar/api-reference@1.87.1/dist/browser/standalone.js';

    /**
     * SRI of SCALAR_URL: the same bytes as `package/dist/browser/standalone.js` of the npm
     * tarball (`npm view @scalar/api-reference@1.87.1 dist.integrity`, sha512-uGvC83D1…).
     */
    public const string SCALAR_INTEGRITY = 'sha384-YfnkC9iq1snsT68j3AW/rvMG5aX/CARjtg3Tou/l5rhf1PlV3S0vObPxeocU4ksK';

    /** @var \WeakMap<Route, true>|null the routes register() added */
    private static ?\WeakMap $routes = null;

    private function __construct()
    {
    }

    /**
     * @param ?string $assetUrl Scalar's standalone script served from elsewhere: a path on this
     *        origin (`/assets/scalar.js`) or an `https://` URL. Default: SCALAR_URL.
     * @param ?string $assetIntegrity its SRI (`sha384-…`); required for an `https://` URL
     */
    public static function register(
        App $app,
        string $path = '/docs',
        string $title = 'Nimbus API',
        string $version = '1.0.0',
        ?string $assetUrl = null,
        ?string $assetIntegrity = null,
    ): void {
        [$scriptUrl, $integrity, $scriptSource] = self::asset($assetUrl, $assetIntegrity);
        $path = '/' . trim($path, '/');
        $document = null;
        $documentRoute = $app->get($path . '/openapi.json', static function (Request $request, Response $response) use (&$document, $app, $title, $version): Response {
            $document ??= OpenApiGenerator::forApp($app, $title, $version)->toJson();
            return $response->header('content-type', 'application/json')->send($document);
        });
        $html = '<!doctype html><html><head><meta charset="utf-8"><title>' . htmlspecialchars($title) . '</title>'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"></head><body>'
            // A data block Scalar reads its settings from, not a script: the policy allows none inline.
            . '<script id="api-reference" type="application/json" data-url="' . htmlspecialchars($path . '/openapi.json') . '"'
            . ' data-configuration="' . htmlspecialchars('{"withDefaultFonts":false}') . '"></script>'
            . '<script src="' . htmlspecialchars($scriptUrl) . '"'
            . ($integrity === null ? '' : ' integrity="' . htmlspecialchars($integrity) . '" crossorigin="anonymous"')
            . '></script></body></html>';
        $policy = self::contentSecurityPolicy($scriptSource);
        $pageRoute = $app->get($path, static fn (Request $request, Response $response): Response => $response
            ->header('content-type', 'text/html; charset=utf-8')
            ->header('content-security-policy', $policy)
            ->header('x-content-type-options', 'nosniff')
            ->header('referrer-policy', 'no-referrer')
            ->send($html));

        /** @var \WeakMap<Route, true> $routes */
        $routes = self::$routes ?? new \WeakMap();
        $routes[$documentRoute->definition()] = true;
        $routes[$pageRoute->definition()] = true;
        self::$routes = $routes;
    }

    /** True for the routes register() added: the documentation is not part of the API it describes. */
    public static function serves(Route $route): bool
    {
        return isset(self::$routes[$route]);
    }

    /**
     * Scalar renders with its own inline styles; its data, images and fonts come from the page's
     * origin. Nothing may frame the page, and nothing on it may submit a form or change its base.
     */
    private static function contentSecurityPolicy(string $scriptSource): string
    {
        return implode('; ', [
            "default-src 'none'",
            'script-src ' . $scriptSource,
            "style-src 'unsafe-inline'",
            "img-src 'self' data:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "base-uri 'none'",
            "form-action 'none'",
            "frame-ancestors 'none'",
        ]);
    }

    /** @return array{string, ?string, string} the script URL, its SRI and its CSP source */
    private static function asset(?string $url, ?string $integrity): array
    {
        if ($url === null) {
            if ($integrity !== null) {
                throw new \InvalidArgumentException('assetIntegrity applies to assetUrl only.');
            }
            return [self::SCALAR_URL, self::SCALAR_INTEGRITY, self::SCALAR_URL];
        }
        if ($integrity !== null && preg_match('#^sha(256|384|512)-[A-Za-z0-9+/]+={0,2}$#D', $integrity) !== 1) {
            throw new \InvalidArgumentException('assetIntegrity must be an SRI hash such as sha384-<base64>.');
        }
        if (preg_match('#^/(?!/)[^\s"\'<>\\\\]*$#D', $url) === 1) {
            return [$url, $integrity, "'self'"];
        }
        // A CSP source is a URL without query or fragment, so the policy can name exactly this file.
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('#[\s"\'<>;,\\\\]#', $url) === 1) {
            throw new \InvalidArgumentException('assetUrl must be a path on this origin or an https:// URL without a query.');
        }
        if ($integrity === null) {
            throw new \InvalidArgumentException('An https:// assetUrl needs its assetIntegrity (sha384-…).');
        }
        return [$url, $integrity, $url];
    }
}
