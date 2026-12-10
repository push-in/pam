<?php

declare(strict_types=1);

namespace Nimbus\Permission;

use Nimbus\Auth\Abilities;
use Nimbus\Auth\Gate;
use Nimbus\Auth\Principal;
use Nimbus\Auth\TokenPrincipal;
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
 *
 * A token principal counts only the roles its scope names: `role:admin`, `role:*` or `*`. A
 * token issued for `orders:read` does not pass `role:admin` because its owner is an admin,
 * as a role never widens what a narrowly scoped token may do (see `PermissionGate`).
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
        if (!self::hasAnyRole($this->container, $principal, $this->roles)) {
            throw new HttpException(403, ProblemCode::Forbidden, 'This action is not authorized.');
        }
        return $next->handle($request, $response);
    }

    /**
     * Whether the principal has any of the roles, counting for a token only the roles its
     * scope covers as `role:<name>`.
     *
     * @internal
     * @param list<string> $roles
     */
    public static function hasAnyRole(Container $container, Principal $principal, array $roles): bool
    {
        if ($principal instanceof TokenPrincipal) {
            $roles = array_values(array_filter(
                $roles,
                static fn (string $role): bool => Abilities::allows($principal->abilities, 'role:' . $role),
            ));
        }
        if ($roles === [] || !self::validSubject($principal->identifier())) {
            return false;
        }
        $permissions = $container->has(Permissions::class) ? $container->get(Permissions::class) : null;
        return $permissions instanceof Permissions && $permissions->hasRole($principal->identifier(), $roles);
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
