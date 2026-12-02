<?php

declare(strict_types=1);

namespace Nimbus\Auth;

use Nimbus\App;
use Pam\Contracts\Http\MiddlewareInterface;

/**
 * Routes a package adds under the account routes of `AuthRoutes` (`SocialLogin` of
 * pushinbr/nimbus-socialite registers `/oauth/{provider}` through it).
 */
interface AuthRouteExtension
{
    /** @param list<MiddlewareInterface|callable> $middleware The throttle of the account routes. */
    public function routes(App $app, string $path, array $middleware = []): void;
}
