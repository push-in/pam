<?php

declare(strict_types=1);

namespace Nimbus\Admin;

use Nimbus\Auth\AuthContext;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Gate;
use Nimbus\Auth\Principal;
use Nimbus\Container\Container;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Session\Session;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * @internal Signs the admin user in and requires the `viewAdmin` ability. Guests get 401 JSON
 * on the API and a redirect to the login page on the application shell; 403/404 on the shell
 * become a short HTML page. Adds the security headers of the panel.
 */
final readonly class AdminMiddleware implements MiddlewareInterface
{
    public const string CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; "
        . "font-src 'self' data:; connect-src 'self'; object-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";

    public function __construct(
        private AdminPanel $panel,
        private Container $container,
    ) {
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        if (!$this->container->scopedValue(Session::class) instanceof Session) {
            throw new \LogicException('The admin panel requires Nimbus\\Session\\SessionServiceProvider.');
        }
        $authenticator = $this->container->has(Authenticator::class) ? $this->container->get(Authenticator::class) : null;
        if (!$authenticator instanceof Authenticator) {
            throw new \LogicException('The admin panel requires an Auth\\Authenticator such as SessionAuthenticator.');
        }
        $api = $this->panel->isApi($request);
        $principal = $authenticator->authenticate($request);
        if ($principal === null) {
            $login = $this->panel->login();
            if (!$api && $login !== null && in_array($request->method, ['GET', 'HEAD'], true)) {
                $target = $request->path . (($query = http_build_query($request->query())) !== '' ? '?' . $query : '');
                return $response->status(302)
                    ->header('location', $login . (str_contains($login, '?') ? '&' : '?') . 'redirect=' . rawurlencode($target))
                    ->send(null);
            }
            throw new HttpException(401, ProblemCode::Unauthenticated, 'Authentication is required.');
        }
        $this->container
            ->scopedInstance(Principal::class, $principal)
            ->scopedInstance(AuthContext::class, new AuthContext($principal));
        try {
            $gate = $this->container->get(Gate::class);
            // The panel stays closed until the application defines `viewAdmin` (or a before()
            // hook decides): a principal's own can() or a token scope is not enough.
            if (!$gate instanceof Gate
                || (!$gate->has('viewAdmin') && !$gate->hasBeforeHooks())
                || !$gate->check($principal, 'viewAdmin')
            ) {
                throw new HttpException(403, ProblemCode::Forbidden, 'This action is not authorized.');
            }
            $response = $next->handle($request, $response);
        } catch (HttpException $error) {
            if ($api || !in_array($error->status, [403, 404], true)) {
                throw $error;
            }
            $response = $response->status($error->status)
                ->header('content-type', 'text/html; charset=utf-8')
                ->send($this->errorPage($this->panel->text($error->status === 403 ? 'forbidden' : 'not_found')));
        }
        return $response
            ->header('cache-control', 'no-store, private')
            ->header('x-frame-options', 'DENY')
            ->header('x-content-type-options', 'nosniff')
            ->header('referrer-policy', 'same-origin')
            ->header('content-security-policy', $this->panel->contentSecurityPolicy());
    }

    private function errorPage(string $message): string
    {
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        return '<!doctype html><html lang="' . $escape($this->panel->text('lang')) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $escape($this->panel->displayTitle()) . '</title></head>'
            . '<body><main><p>' . $escape($message) . '</p></main></body></html>';
    }
}
