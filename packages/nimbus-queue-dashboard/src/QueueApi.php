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
        $this->authorize(QueueDashboard::MANAGE);
        $queue = $this->queue($request);
        if (!$queue->retryFailed(self::id($request))) {
            throw new HttpException(404, ProblemCode::NotFound, 'Failed job not found.');
        }
        return self::json($response, ['retried' => 1]);
    }

    public function forgetOne(Request $request, Response $response): Response
    {
        $this->authorize(QueueDashboard::MANAGE);
        $queue = $this->queue($request);
        if (!$queue->forgetFailed(self::id($request))) {
            throw new HttpException(404, ProblemCode::NotFound, 'Failed job not found.');
        }
        return self::json($response, ['forgotten' => 1]);
    }

    public function retryMany(Request $request, Response $response): Response
    {
        $this->authorize(QueueDashboard::MANAGE);
        $queue = $this->queue($request);
        $retried = 0;
        foreach (self::selection($request, $queue) as $id) {
            $retried += $queue->retryFailed($id) ? 1 : 0;
        }
        return self::json($response, ['retried' => $retried]);
    }

    public function forgetMany(Request $request, Response $response): Response
    {
        $this->authorize(QueueDashboard::MANAGE);
        $queue = $this->queue($request);
        $forgotten = 0;
        foreach (self::selection($request, $queue) as $id) {
            $forgotten += $queue->forgetFailed($id) ? 1 : 0;
        }
        return self::json($response, ['forgotten' => $forgotten]);
    }

    private function authorize(string $ability): void
    {
        if ($this->gate->principal() === null) {
            throw new HttpException(401, ProblemCode::Unauthenticated, 'Authentication is required.');
        }
        if (!$this->allows($ability)) {
            throw new HttpException(403, ProblemCode::Forbidden, 'This action is not authorized.');
        }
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
     * The ids of a bulk call: `{"ids": [...]}` (1 to 1,000 strings) or `{"all": true}`
     * (the 1,000 most recent failed jobs).
     *
     * @return list<string>
     */
    private static function selection(Request $request, InspectableQueue $queue): array
    {
        try {
            $body = $request->body() === '' ? null : $request->json();
        } catch (\JsonException) {
            throw self::invalid('body', 'The body must be JSON.');
        }
        if (is_array($body) && ($body['all'] ?? null) === true) {
            return array_map(static fn ($job): string => $job->id, $queue->failed(QueueDashboard::MAXIMUM_BULK));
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
        return array_values($selection);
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
