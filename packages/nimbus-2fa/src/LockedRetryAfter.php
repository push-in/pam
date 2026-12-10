<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * @internal Adds `Retry-After` to the 429 of a locked subject on the routes of `TwoFactorRoutes`;
 *           the error renderer writes the problem body on the same response.
 */
final readonly class LockedRetryAfter implements MiddlewareInterface
{
    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        try {
            return $next->handle($request, $response);
        } catch (TwoFactorLockedException $locked) {
            $response->header('retry-after', (string) $locked->retryAfter);
            throw $locked;
        }
    }
}
