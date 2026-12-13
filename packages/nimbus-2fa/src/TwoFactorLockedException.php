<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;

/**
 * 429 while wrong codes keep a subject locked. `$retryAfter` is the number of seconds until the
 * lock ends; the routes of `TwoFactorRoutes` send it as the `Retry-After` header.
 */
final class TwoFactorLockedException extends HttpException
{
    public readonly int $retryAfter;

    public function __construct(int $retryAfter)
    {
        $this->retryAfter = max(1, $retryAfter);
        parent::__construct(429, ProblemCode::RateLimited, 'Too many wrong codes; try again later.');
    }
}
