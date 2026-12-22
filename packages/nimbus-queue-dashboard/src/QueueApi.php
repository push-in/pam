<?php

declare(strict_types=1);

namespace Nimbus\QueueDashboard;

use Nimbus\Auth\Gate;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Jobs\InspectableQueue;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * @internal The HTTP handlers of {@see QueueDashboard::routes()}. Holds no request state.
 */
final readonly class QueueApi
{
    public function __construct(
        private QueueDashboard $dashboard,
        private Gate $gate,
    ) {
    }

    public function overview(Request $request, Response $response): Response
    {
        $this->authorize(QueueDashboard::VIEW);
        return self::json($response, $this->dashboard->overview($this->allows(QueueDashboard::MANAGE)));
    }

    public function jobs(Request $request, Response $response): Response
    {
        $this->authorize(QueueDashboard::VIEW);
        $queue = $this->queue($request);
        $query = $request->query();
        $state = $query['state'] ?? 'pending';
        if (!in_array($state, ['pending', 'delayed', 'running', 'failed'], true)) {
            throw self::invalid('state', 'The state must be pending, delayed, running or failed.');
        }
        $limit = $query['limit'] ?? '50';
        if (!is_scalar($limit) || preg_match('/^[1-9][0-9]{0,2}$/D', (string) $limit) !== 1 || (int) $limit > QueueDashboard::MAXIMUM_LIMIT) {
            throw self::invalid('limit', 'The limit must be an integer from 1 to ' . QueueDashboard::MAXIMUM_LIMIT . '.');
        }
        /** @var int<1, 200> $rows */
        $rows = (int) $limit;
        return self::json($response, ['data' => $this->dashboard->jobs($queue->name(), $state, $rows)]);
    }

    public function retryOne(Request $request, Response $response): Response
    {
        $this->authorize(QueueDashboard::MANAGE, $request);
        $queue = $this->queue($request);
        if (!$queue->retryFailed(self::id($request))) {
            throw new HttpException(404, ProblemCode::NotFound, 'Failed job not found.');
        }
        return self::json($response, ['retried' => 1]);
    }

    public function forgetOne(Request $request, Response $response): Response
    {
        $this->authorize(QueueDashboard::MANAGE, $request);
        $queue = $this->queue($request);
        if (!$queue->forgetFailed(self::id($request))) {
            throw new HttpException(404, ProblemCode::NotFound, 'Failed job not found.');
        }
        return self::json($response, ['forgotten' => 1]);
    }

    public function retryMany(Request $request, Response $response): Response
    {
        $this->authorize(QueueDashboard::MANAGE, $request);
        $queue = $this->queue($request);
        return self::json($response, ['retried' => self::each($request, $queue, $queue->retryFailed(...))]);
    }

    public function forgetMany(Request $request, Response $response): Response
    {
        $this->authorize(QueueDashboard::MANAGE, $request);
        $queue = $this->queue($request);
        return self::json($response, ['forgotten' => self::each($request, $queue, $queue->forgetFailed(...))]);
    }

    /** Writes (`$request` given) also refuse a request a browser sent from another origin. */
    private function authorize(string $ability, ?Request $request = null): void
    {
        if ($this->gate->principal() === null) {
            throw new HttpException(401, ProblemCode::Unauthenticated, 'Authentication is required.');
        }
        if (!$this->allows($ability)) {
            throw new HttpException(403, ProblemCode::Forbidden, 'This action is not authorized.');
        }
        if ($request !== null && self::crossOrigin($request)) {
            throw new HttpException(403, ProblemCode::Forbidden, 'Cross-origin requests cannot change queues.');
        }
    }

    /**
     * Defence in depth against CSRF when the application mounts the API behind a cookie
     * session without VerifyCsrfTokenMiddleware: the same rule as Go's CrossOriginProtection.
     * `Sec-Fetch-Site` decides when the browser sends it (`same-origin` and `none` pass);
     * otherwise `Origin` must name the `Host` of the request. A request with neither header
     * is not from a browser and passes, and so does one with a `Bearer` token, which a
     * cross-site page cannot add without a CORS preflight. Other schemes do not pass: the
     * browser stores Basic, Digest and Negotiate credentials and sends them by itself on a
     * cross-site form POST.
     */
    private static function crossOrigin(Request $request): bool
    {
        if (preg_match('/^\s*bearer\s+\S/i', $request->getHeader('authorization') ?? '') === 1) {
            return false;
        }
        $site = $request->getHeader('sec-fetch-site');
        if ($site !== null) {
            return !in_array(strtolower(trim($site)), ['same-origin', 'none'], true);
        }
        $origin = $request->getHeader('origin');
        if ($origin === null) {
            return false;
        }
        $parts = parse_url(trim($origin));
        $host = strtolower(trim($request->getHeader('host') ?? ''));
        if (!is_array($parts) || !isset($parts['host']) || $host === '') {
            return true;
        }
        $authority = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return $authority !== $host;
    }

    /** Denied while the ability is undefined and no before() hook may decide it. */
    private function allows(string $ability): bool
    {
        $principal = $this->gate->principal();
        return $principal !== null
            && ($this->gate->has($ability) || $this->gate->hasBeforeHooks())
            && $this->gate->check($principal, $ability);
    }

    private function queue(Request $request): InspectableQueue
    {
        return $this->dashboard->find((string) $request->route('queue', ''))
            ?? throw new HttpException(404, ProblemCode::NotFound, 'Queue not found.');
    }

    private static function id(Request $request): string
    {
        $id = (string) $request->route('id', '');
        if ($id === '' || strlen($id) > 255) {
            throw new HttpException(404, ProblemCode::NotFound, 'Failed job not found.');
        }
        return $id;
    }

    /**
     * Runs `$action` on the ids of a bulk call and counts the successes: `{"ids": [...]}`
     * (1 to 1,000 strings) or `{"all": true}` (up to 1,000 failed jobs, most recent first).
     * `all` reads the failed jobs {@see QueueDashboard::BULK_BATCH} at a time, since each
     * FailedJob carries its whole payload (up to 64 KiB), and stops at a batch that brings
     * no id it has not seen (jobs the action left in place).
     *
     * @param \Closure(string): bool $action
     */
    private static function each(Request $request, InspectableQueue $queue, \Closure $action): int
    {
        try {
            $body = $request->body() === '' ? null : $request->json();
        } catch (\JsonException) {
            throw self::invalid('body', 'The body must be JSON.');
        }
        $done = 0;
        if (is_array($body) && ($body['all'] ?? null) === true) {
            $seen = [];
            while (count($seen) < QueueDashboard::MAXIMUM_BULK) {
                $wanted = min(QueueDashboard::BULK_BATCH, QueueDashboard::MAXIMUM_BULK - count($seen));
                $batch = $queue->failed($wanted);
                $fresh = 0;
                foreach ($batch as $job) {
                    if (isset($seen[$job->id]) || count($seen) >= QueueDashboard::MAXIMUM_BULK) {
                        continue;
                    }
                    $seen[$job->id] = true;
                    $fresh++;
                    $done += $action($job->id) ? 1 : 0;
                }
                if ($fresh === 0 || count($batch) < $wanted) {
                    break;
                }
            }
            return $done;
        }
        $ids = is_array($body) ? ($body['ids'] ?? null) : null;
        if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > QueueDashboard::MAXIMUM_BULK) {
            throw self::invalid('ids', 'Send "ids" with 1 to ' . QueueDashboard::MAXIMUM_BULK . ' failed job ids, or "all": true.');
        }
        $selection = [];
        foreach ($ids as $id) {
            if (!is_string($id) || $id === '' || strlen($id) > 255) {
                throw self::invalid('ids', 'Each id must be a non-empty string.');
            }
            $selection[$id] = $id;
        }
        foreach ($selection as $id) {
            $done += $action($id) ? 1 : 0;
        }
        return $done;
    }

    private static function invalid(string $field, string $message): HttpException
    {
        return new HttpException(422, ProblemCode::ValidationFailed, 'The given data was invalid.', ['errors' => [$field => [$message]]]);
    }

    /** @param array<string, mixed> $data */
    private static function json(Response $response, array $data): Response
    {
        return $response->header('cache-control', 'no-store, private')->json($data);
    }
}
