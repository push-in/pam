<?php

declare(strict_types=1);

namespace Nimbus\Middleware;

use Nimbus\Auth\AuthContext;
use Nimbus\Container\Container;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Http\ResponseSnapshot;
use Nimbus\Idempotency\IdempotencyLock;
use Nimbus\Idempotency\IdempotencyRecord;
use Nimbus\Idempotency\IdempotencyStore;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * Replays the stored response of a repeated `Idempotency-Key`. Keys are scoped by the caller:
 * the authenticated principal when the container knows it, otherwise the `Authorization`
 * header, so one client cannot read another's stored response by guessing or reusing its key.
 * Anonymous requests share one scope.
 *
 * With a store that implements `IdempotencyLock`, the first request reserves its key for at
 * most `$lockSeconds` while the handler runs. A repeat that arrives meanwhile gets
 * `409 Conflict` with `Retry-After` (draft-ietf-httpapi-idempotency-key-header) instead of
 * running the handler again. A handler that throws releases the key, so a later repeat runs.
 * Stores without the interface keep the unreserved behavior and log a warning when the
 * middleware is created.
 */
final readonly class IdempotencyMiddleware implements MiddlewareInterface
{
    public function __construct(
        private IdempotencyStore $store,
        private int $ttlSeconds = 86_400,
        private bool $required = true,
        private ?Container $container = null,
        private int $lockSeconds = 60,
    ) {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('Idempotency TTL must be positive.');
        }
        if ($lockSeconds < 1) {
            throw new \InvalidArgumentException('Idempotency lock must be positive.');
        }
        if (!$store instanceof IdempotencyLock && class_exists(\Pam\Observability\Telemetry::class)) {
            \Pam\Observability\Telemetry::log('warning', 'Idempotency store cannot reserve keys; concurrent repeats may run the handler again', [
                'store' => $store::class,
            ]);
        }
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        $key = $request->getHeader('idempotency-key');
        if ($key === null || $key === '') {
            if ($this->required) {
                throw new HttpException(422, ProblemCode::ValidationFailed, 'Idempotency-Key is required.');
            }
            return $next->handle($request, $response);
        }
        if (strlen($key) > 255 || preg_match('/^[\x21-\x7E]+$/D', $key) !== 1) {
            throw new HttpException(422, ProblemCode::ValidationFailed, 'Idempotency-Key is invalid.');
        }

        // Every key carries its scope's prefix, anonymous ones too: an anonymous key can then
        // never spell another scope's key, nor the `lock:` key of a reservation.
        $key = substr(hash('sha256', $this->scope($request)), 0, 32) . ':' . $key;
        $fingerprint = self::fingerprint($request);
        $existing = $this->store->get($key, time());
        if ($existing !== null) {
            return $this->replay($existing, $fingerprint, $response, $request);
        }
        if (!$this->store instanceof IdempotencyLock) {
            return $this->run($key, $fingerprint, $request, $response, $next);
        }

        $token = $this->store->acquire($key, $this->lockSeconds);
        if ($token === null) {
            // The holder may have stored its response between the lookup and the reservation.
            $finished = $this->store->get($key, time());
            if ($finished !== null) {
                return $this->replay($finished, $fingerprint, $response, $request);
            }
            $response->header('retry-after', '1');
            throw new HttpException(409, ProblemCode::Conflict, 'A request with this Idempotency-Key is still being processed.');
        }
        try {
            // A holder that finished just before this reservation left its response behind.
            $finished = $this->store->get($key, time());
            $result = $finished !== null
                ? $this->replay($finished, $fingerprint, $response, $request)
                : $this->run($key, $fingerprint, $request, $response, $next);
        } catch (\Throwable $error) {
            // When the client leaves, the runtime throws its cancellation into this Fiber once and
            // never resumes it: store I/O here would suspend the Fiber for good, holding a
            // connection. The lease frees the key after lockSeconds instead.
            if (!self::cancelled($error)) {
                $this->store->release($key, $token);
            }
            throw $error;
        }
        $this->store->release($key, $token);
        return $result;
    }

    private static function cancelled(\Throwable $error): bool
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause::class === 'Pam\\Internal\\HttpRequestCancelled') {
                return true;
            }
        }
        return false;
    }

    /**
     * The request a key stands for: method, path, query (in canonical order, so `?a=1&b=2` and
     * `?b=2&a=1` are one request), content type and body. The `v2:` prefix tells it from the
     * fingerprint of earlier releases (method, path and body only), which records stored before
     * an upgrade still carry until they expire.
     */
    private static function fingerprint(Request $request): string
    {
        $query = $request->query();
        self::sortKeys($query);
        $contentType = $request->getHeader('content-type') ?? '';
        $contentType = implode(';', array_filter(
            array_map(trim(...), explode(';', strtolower($contentType))),
            static fn (string $part): bool => $part !== '',
        ));

        // Length-prefixed parts cannot run into each other, whatever bytes the path carries.
        $parts = [
            $request->method,
            $request->path,
            http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            $contentType,
            hash('sha256', $request->body()),
        ];
        return 'v2:' . hash('sha256', implode('', array_map(
            static fn (string $part): string => strlen($part) . ':' . $part,
            $parts,
        )));
    }

    /** @param array<mixed> $values */
    private static function sortKeys(array &$values): void
    {
        ksort($values, SORT_STRING);
        foreach ($values as &$value) {
            if (is_array($value)) {
                self::sortKeys($value);
            }
        }
        unset($value);
    }

    private function replay(IdempotencyRecord $record, string $fingerprint, Response $response, Request $request): Response
    {
        if (!str_starts_with($record->fingerprint, 'v2:')) {
            // Stored before the query and content type counted: compare as that release did.
            $fingerprint = hash('sha256', $request->method . "\n" . $request->path . "\n" . $request->body());
        }
        if (!hash_equals($record->fingerprint, $fingerprint)) {
            throw new HttpException(409, ProblemCode::Conflict, 'Idempotency-Key was reused with another request.');
        }
        return $record->response->restore($response)->header('idempotency-replayed', 'true');
    }

    private function run(string $key, string $fingerprint, Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        $result = $next->handle($request, $response);
        $this->store->put($key, new IdempotencyRecord(
            $fingerprint,
            ResponseSnapshot::capture($result),
            time() + $this->ttlSeconds,
        ));
        return $result;
    }

    private function scope(Request $request): string
    {
        $auth = $this->container?->scopedValue(AuthContext::class);
        if ($auth instanceof AuthContext) {
            return 'principal:' . $auth->principal->identifier();
        }
        $authorization = $request->getHeader('authorization');
        return $authorization === null || $authorization === '' ? '' : 'authorization:' . $authorization;
    }
}
