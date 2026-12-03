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
 * `->middleware('role_or_permission:admin|posts.edit')`: passes with any of the names as a
 * role of the principal or as an ability the Gate allows. 401 without a principal, 403 otherwise.
 */
final readonly class RoleOrPermissionMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private array $names;

    /** @param list<string> $names */
    public function __construct(private Container $container, array $names)
    {
        $this->names = RoleMiddleware::names($names);
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        $gate = RoleMiddleware::gate($this->container);
        $principal = $gate->principal();
        if ($principal === null) {
            throw new HttpException(401, ProblemCode::Unauthenticated, 'Authentication is required.');
        }
        $permissions = $this->container->has(Permissions::class) ? $this->container->get(Permissions::class) : null;
        if ($permissions instanceof Permissions && RoleMiddleware::validSubject($principal->identifier())
            && $permissions->hasRole($principal->identifier(), $this->names)
        ) {
            return $next->handle($request, $response);
        }
        foreach ($this->names as $name) {
            if ($gate->check($principal, $name)) {
                return $next->handle($request, $response);
            }
        }
        throw new HttpException(403, ProblemCode::Forbidden, 'This action is not authorized.');
    }
}
