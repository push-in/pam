<?php

declare(strict_types=1);

namespace Nimbus\Middleware;

use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;
use Nimbus\Http\ClientIpResolver;
use Nimbus\Http\JsonEncoding;
use Nimbus\Http\ProblemCode;
use Nimbus\RateLimit\MemoryRateLimitStore;
use Nimbus\RateLimit\RateLimitStore;

/**
 * A token bucket per key: `$requestsPerSecond`, with bursts of up to `$burst` requests (or
 * `$requestsPerSecond` when it is 0), kept in `$store` (a bounded in-memory store by default).
 * Without a `$keyResolver`, the key is the client of `REMOTE_ADDR` through
 * `ClientIpResolver::rateLimitKey()`: the IPv4 address or the IPv6 /56 network.
 */
final class RateLimitMiddleware implements MiddlewareInterface
{
    private readonly RateLimitStore $store;

    /** @var \Closure(Request): string */
    private readonly \Closure $keyResolver;

    public function __construct(
        private readonly int $requestsPerSecond,
        private readonly int $burst = 0,
        private readonly int $maxBuckets = 65_536,
        private readonly float $idleTtlSeconds = 300.0,
        ?RateLimitStore $store = null,
        ?callable $keyResolver = null,
    ) {
        if ($requestsPerSecond < 1 || $burst < 0 || $maxBuckets < 1 || $idleTtlSeconds <= 0) {
            throw new \InvalidArgumentException('Rate limit configuration is invalid.');
        }
        $this->store = $store ?? new MemoryRateLimitStore($maxBuckets, $idleTtlSeconds);
        $this->keyResolver = $keyResolver === null
            ? (new ClientIpResolver())->rateLimitKey(...)
            : \Closure::fromCallable($keyResolver);
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        $key = ($this->keyResolver)($request);
        if ($key === '') {
            throw new \UnexpectedValueException('The rate-limit key resolver returned an empty key.');
        }
        $capacity = $this->burst > 0 ? $this->burst : $this->requestsPerSecond;
        $decision = $this->store->consume($key, $this->requestsPerSecond, $capacity, microtime(true));
        $response
            ->header('x-ratelimit-limit', (string) $decision->limit)
            ->header('x-ratelimit-remaining', (string) $decision->remaining);
        if (!$decision->allowed) {
            return JsonEncoding::respond(
                $response->header('retry-after', (string) $decision->retryAfterSeconds),
                [
                    'type' => ProblemCode::RateLimited->type(),
                    'title' => 'Too Many Requests',
                    'status' => 429,
                    'code' => ProblemCode::RateLimited->value,
                ],
                429,
                contentType: 'application/problem+json; charset=utf-8',
            );
        }
        return $next->handle($request, $response);
    }
}
