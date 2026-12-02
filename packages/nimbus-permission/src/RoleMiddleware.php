<?php

declare(strict_types=1);

namespace Nimbus\Permission;

use Nimbus\Auth\Gate;
use Nimbus\Container\Container;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * Lets the request through when the authenticated principal has any of the roles, in the
 * request's team (`TeamContext`) or globally: `->middleware('role:admin|editor')` or
 * `new RoleMiddleware($container, ['admin', 'editor'])`. Answers 401 without a principal and
 * 403 without the role. Put it after the authentication middleware (`->auth()`).
 */
final readonly class RoleMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private array $roles;

    /** @param list<string> $roles Names; each may also be a `a|b` list. */
    public function __construct(private Container $container, array $roles)
    {
        $this->roles = self::names($roles);
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        $principal = self::gate($this->container)->principal();
        if ($principal === null) {
            throw new HttpException(401, ProblemCode::Unauthenticated, 'Authentication is required.');
        }
        $permissions = $this->container->has(Permissions::class) ? $this->container->get(Permissions::class) : null;
        if (!$permissions instanceof Permissions || !self::validSubject($principal->identifier())
            || !$permissions->hasRole($principal->identifier(), $this->roles)
        ) {
            throw new HttpException(403, ProblemCode::Forbidden, 'This action is not authorized.');
        }
        return $next->handle($request, $response);
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    public static function names(array $values): array
    {
        $names = [];
        foreach ($values as $value) {
            foreach (explode('|', $value) as $name) {
                $name = trim($name);
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }
        if ($names === []) {
            throw new \InvalidArgumentException('The middleware needs at least one role or permission name.');
        }
        return array_values(array_unique($names));
    }

    /** @internal */
    public static function validSubject(string $subject): bool
    {
        return $subject !== '' && strlen($subject) <= 191;
    }

    /** @internal */
    public static function gate(Container $container): Gate
    {
        $gate = $container->get(Gate::class);
        return $gate instanceof Gate ? $gate : new Gate($container);
    }
}
