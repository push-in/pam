<?php

declare(strict_types=1);

namespace Nimbus\Permission;

use Nimbus\Container\Container;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * Lets the request through when the Gate allows any of the abilities for the authenticated
 * principal: `->middleware('permission:posts.edit|posts.publish')`. Through the Gate, the
 * permission tables (`PermissionGate`), policies, definitions and token scopes all count.
 * Answers 401 without a principal and 403 otherwise.
 */
final readonly class PermissionMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private array $permissions;

    /** @param list<string> $permissions Names; each may also be a `a|b` list. */
    public function __construct(private Container $container, array $permissions)
    {
        $this->permissions = RoleMiddleware::names($permissions);
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        $gate = RoleMiddleware::gate($this->container);
        $principal = $gate->principal();
        if ($principal === null) {
            throw new HttpException(401, ProblemCode::Unauthenticated, 'Authentication is required.');
        }
        foreach ($this->permissions as $permission) {
            if ($gate->check($principal, $permission)) {
                return $next->handle($request, $response);
            }
        }
        throw new HttpException(403, ProblemCode::Forbidden, 'This action is not authorized.');
    }
}
