<?php

declare(strict_types=1);

namespace Nimbus\Maintenance;

use Nimbus\Http\Cookie;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Http\RequestCookies;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * Answers every request with the maintenance status (503 by default,
 * `ProblemCode::ServiceUnavailable`, with `Retry-After`) while `bin/nimbus down`
 * is active. Register it first, so nothing else runs during maintenance:
 *
 * ```php
 * $app->middleware(MaintenanceMiddleware::fromEnvironment($root)); // the application root
 * ```
 *
 * Pass the application root: `bin/nimbus` always writes under it, while the default
 * is the worker's working directory, which differs when the server was started
 * from elsewhere.
 *
 * Still served: the `$except` paths (health, readiness and metrics by default),
 * the `--allow` paths of `down`, and requests that carry the `--secret`, either in
 * the `X-Maintenance-Bypass` header or in the cookie set by visiting `/<secret>`.
 */
final readonly class MaintenanceMiddleware implements MiddlewareInterface
{
    public const string BYPASS_HEADER = 'x-maintenance-bypass';

    public const string BYPASS_COOKIE = 'nimbus_maintenance';

    /** Health, readiness and metrics stay up so orchestrators and scrapers keep working. */
    public const array DEFAULT_EXCEPT = ['/health', '/ready', '/metrics', '/metrics/*'];

    private const int COOKIE_SECONDS = 43_200;

    /** @param list<string> $except Paths always served; a trailing `*` matches a prefix. */
    public function __construct(
        private MaintenanceMode $mode,
        private array $except = self::DEFAULT_EXCEPT,
    ) {
    }

    /** @param list<string> $except */
    public static function fromEnvironment(?string $root = null, array $except = self::DEFAULT_EXCEPT): self
    {
        return new self(MaintenanceMode::fromEnvironment($root), $except);
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        $state = $this->mode->current();
        if ($state === null
            || MaintenanceState::matches($request->path, $this->except)
            || $state->allows($request->path)
        ) {
            return $next->handle($request, $response);
        }
        $now = time();
        if ($state->secretHash !== null) {
            if ($state->acceptsSecret($request->getHeader(self::BYPASS_HEADER) ?? '')
                || $state->acceptsCookie(RequestCookies::fromRequest($request)->get(self::BYPASS_COOKIE) ?? '', $now)
            ) {
                return $next->handle($request, $response);
            }
            if (in_array($request->method, ['GET', 'HEAD'], true) && $this->visitsSecret($state, $request->path)) {
                $cookie = new Cookie(
                    self::BYPASS_COOKIE,
                    $state->bypassCookie($now + self::COOKIE_SECONDS),
                    self::COOKIE_SECONDS,
                    secure: self::secure($request),
                );
                return $response
                    ->status(302)
                    ->header('location', '/')
                    ->header('cache-control', 'no-store')
                    ->addHeader('set-cookie', $cookie->toHeader($now))
                    ->send(null);
            }
        }
        if ($state->retryAfter !== null) {
            $response->header('retry-after', (string) $state->retryAfter);
        }
        $response->header('cache-control', 'no-store');
        throw new HttpException($state->status, ProblemCode::ServiceUnavailable, $state->message ?? 'Service Unavailable');
    }

    private function visitsSecret(MaintenanceState $state, string $path): bool
    {
        $candidate = substr($path, 1);
        return strlen($candidate) >= 16 && strlen($candidate) <= 255 && !str_contains($candidate, '/')
            && $state->acceptsSecret(rawurldecode($candidate));
    }

    /** The Secure flag only keeps the cookie off plain HTTP, so a forged proto header gains nothing. */
    private static function secure(Request $request): bool
    {
        if (($_SERVER['HTTPS'] ?? 'off') === 'on') {
            return true;
        }
        $proto = $request->getHeader('x-forwarded-proto') ?? '';
        return strtolower(trim((string) strrchr(',' . $proto, ','), ", \t")) === 'https';
    }
}
