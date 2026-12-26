<?php

declare(strict_types=1);

namespace Nimbus\Admin;

use Nimbus\Auth\Gate;
use Nimbus\Auth\Principal;
use Nimbus\Container\Container;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;

/** @internal Requires the ability of an admin tool; runs after AdminMiddleware signed the user in. */
final readonly class AdminToolMiddleware implements MiddlewareInterface
{
    public function __construct(
        private Container $container,
        private string $ability,
    ) {
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        if (!self::granted($this->container, $this->ability)) {
            throw new HttpException(403, ProblemCode::Forbidden, 'This action is not authorized.');
        }
        return $next->handle($request, $response);
    }

    /**
     * `viewAdmin` was already checked by the panel; any other ability needs a Gate rule (or a
     * before() hook) that grants it: a principal's own can() or a token scope is not enough.
     */
    public static function granted(Container $container, string $ability): bool
    {
        $gate = $container->get(Gate::class);
        $principal = $container->scopedValue(Principal::class);
        if (!$gate instanceof Gate || !$principal instanceof Principal) {
            return false;
        }
        if ($ability === 'viewAdmin') {
            return true;
        }
        return ($gate->has($ability) || $gate->hasBeforeHooks()) && $gate->check($principal, $ability);
    }
}
