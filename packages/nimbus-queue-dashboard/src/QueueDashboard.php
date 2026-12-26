<?php

declare(strict_types=1);

namespace Nimbus\QueueDashboard;

use Nimbus\Admin\AdminPanel;
use Nimbus\App;
use Nimbus\Auth\Gate;
use Nimbus\Cache\Store;
use Nimbus\Jobs\DatabaseJobQueue;
use Nimbus\Jobs\FailedJob;
use Nimbus\Jobs\InspectableQueue;
use Nimbus\Jobs\JobCodec;
use Nimbus\Jobs\JobHandler;
use Nimbus\Jobs\JobOutcome;
use Nimbus\Jobs\QueueCounts;
use Nimbus\Jobs\QueuedJob;
use Nimbus\Jobs\QueuedJobState;
use Nimbus\Metrics\MetricsRegistry;
use Nimbus\RouteRegistrar;
use Pam\Contracts\Http\MiddlewareInterface;

/**
 * Queue dashboard over registered {@see InspectableQueue} instances: counts by state,
 * per-minute throughput (with {@see QueueStats}), job lists, failed-job retry and
 * forget, and Prometheus gauges sampled at scrape time.
 *
 * Reads require the `viewQueues` ability and changes `manageQueues`. Both are denied
 * until the application defines them on the Gate (or a Gate::before() hook decides):
 * a principal's own can() or a wildcard token scope is not enough.
 */
final class QueueDashboard
{
    public const string VIEW = 'viewQueues';
    public const string MANAGE = 'manageQueues';
    /** Most rows a job list returns. */
    public const int MAXIMUM_LIMIT = 200;
    /** Most failed jobs one bulk retry or forget call handles. */
    public const int MAXIMUM_BULK = 1_000;
    /** Failed jobs read per round of a bulk `all` call (each carries its whole payload). */
    public const int BULK_BATCH = 100;

    /** @var array<string, array{queue: InspectableQueue, driver: string}> */
    private array $queues = [];
    /** @var \Closure(): int */
    private readonly \Closure $clock;
    /** @var array{at: int, counts: array<string, QueueCounts>}|null Counts of one scrape, shared by the four gauges. */
    private ?array $scrape = null;

    /** @param ?\Closure(): int $clock Seconds since the epoch; defaults to time(). */
    public function __construct(
        private readonly Gate $gate,
        private readonly ?QueueStats $stats = null,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    /** A dashboard using the application's Gate; throughput is kept in `$stats` when given. */
    public static function fromApp(App $app, ?Store $stats = null): self
    {
        $gate = $app->container()->get(Gate::class);
        if (!$gate instanceof Gate) {
            throw new \LogicException('The container does not resolve Nimbus\\Auth\\Gate.');
        }
        return new self($gate, $stats === null ? null : new QueueStats($stats));
    }

    /**
     * Adds a queue under its name(). `$driver` is reported as is; by default `database`
     * for DatabaseJobQueue, `redis` for RedisJobQueue and `other` for anything else.
     */
    public function queue(InspectableQueue $queue, ?string $driver = null): self
    {
        $name = $queue->name();
        if ($name === '' || isset($this->queues[$name])) {
            throw new \InvalidArgumentException("The queue \"{$name}\" is empty or already registered.");
        }
        $this->queues[$name] = ['queue' => $queue, 'driver' => $driver ?? self::driverOf($queue)];
        return $this;
    }

    /** @return array<string, InspectableQueue> By name, in registration order. */
    public function queues(): array
    {
        return array_map(static fn (array $entry): InspectableQueue => $entry['queue'], $this->queues);
    }

    public function stats(): ?QueueStats
    {
        return $this->stats;
    }

    /**
     * Wraps the handler of a worker of `$queue` so its runs feed the throughput charts.
     *
     * @param JobHandler|callable(object): JobOutcome $handler
     */
    public function recording(JobHandler|callable $handler, string $queue): RecordingJobHandler
    {
        if ($this->stats === null) {
            throw new \LogicException('The dashboard has no QueueStats; pass a cache store to record throughput.');
        }
        return new RecordingJobHandler($handler, $this->stats, $queue);
    }

    /**
     * Counts and throughput of every queue: the body of `GET {base}`.
     *
     * @return array{queues: list<array<string, mixed>>, generatedAt: int, canManage: bool}
     */
    public function overview(bool $canManage = false): array
    {
        $now = ($this->clock)();
        $queues = [];
        foreach ($this->queues as $name => $entry) {
            $counts = $entry['queue']->counts($now);
            $queues[] = [
                'name' => $name,
                'driver' => $entry['driver'],
                'counts' => [
                    'pending' => $counts->pending,
                    'delayed' => $counts->delayed,
                    'running' => $counts->running,
                    'failed' => $counts->failed,
                ],
                'throughput' => $this->throughput($name, $now),
            ];
        }
        return ['queues' => $queues, 'generatedAt' => $now, 'canManage' => $canManage];
    }

    /**
     * Jobs of one queue and state (`pending`, `delayed`, `running` or `failed`), without
     * payloads: the `data` of `GET {base}/{queue}/jobs`.
     *
     * @param int<1, 200> $limit
     * @return list<array{id: string, name: ?string, attempts: int, maxAttempts: ?int, availableAt: ?int, leaseUntil: ?int, failure: ?string, failedAt: ?int}>
     * @throws \OutOfBoundsException When the queue is not registered.
     */
    public function jobs(string $queue, string $state, int $limit = 50): array
    {
        $inspectable = $this->find($queue) ?? throw new \OutOfBoundsException("Unknown queue {$queue}.");
        if ($state === 'failed') {
            return array_map(self::failedRow(...), $inspectable->failed($limit));
        }
        $queuedState = QueuedJobState::tryFrom($state) ?? throw new \InvalidArgumentException("Unknown job state {$state}.");
        return array_map(self::queuedRow(...), $inspectable->jobs($queuedState, ($this->clock)(), $limit));
    }

    /**
     * Registers the HTTP API on relative paths of `$routes`: `GET ''`, `GET {queue}/jobs`,
     * `POST {queue}/failed/{id}/retry`, `POST {queue}/failed/retry`, `DELETE {queue}/failed/{id}`
     * and `POST {queue}/failed/forget`. Authentication comes from the group; the abilities
     * are checked by each handler.
     */
    public function routes(RouteRegistrar $routes): void
    {
        $api = new QueueApi($this, $this->gate);
        $routes->get('', $api->overview(...));
        $routes->get('{queue}/jobs', $api->jobs(...));
        $routes->post('{queue}/failed/retry', $api->retryMany(...));
        $routes->post('{queue}/failed/forget', $api->forgetMany(...));
        $routes->post('{queue}/failed/{id}/retry', $api->retryOne(...));
        $routes->delete('{queue}/failed/{id}', $api->forgetOne(...));
    }

    /**
     * Adds the dashboard to the admin panel of `pushinbr/nimbus-admin` as its `queues` tool,
     * opened by `viewQueues`: the routes of routes() under `{prefix}/api/tools/queues`, behind
     * the panel's login, `viewAdmin` and CSRF check.
     */
    public function admin(AdminPanel $panel, string $label = 'Queues'): AdminPanel
    {
        return $panel->tool('queues', $label, $this->routes(...), self::VIEW);
    }

    /**
     * Mounts the API under `$prefix` for applications without the admin panel. The given
     * middleware run first (session, CSRF for cookie sessions, throttling), then
     * authentication through the container's Authenticator.
     *
     * @param MiddlewareInterface|callable|class-string<MiddlewareInterface>|non-empty-string ...$middleware
     */
    public function mount(App $app, string $prefix = '/queues', MiddlewareInterface|callable|string ...$middleware): void
    {
        $routes = $app->prefix($prefix);
        if ($middleware !== []) {
            $routes = $routes->middleware(array_values($middleware));
        }
        $routes->auth()->group($this->routes(...));
    }

    /**
     * Registers `nimbus_queue_pending`, `nimbus_queue_delayed`, `nimbus_queue_running` and
     * `nimbus_queue_failed`, labelled by `queue`. Counts are read only when the registry
     * renders, once per scrape for the four gauges.
     */
    public function metrics(MetricsRegistry $registry): void
    {
        $gauges = [
            'pending' => 'Jobs available now and waiting for a worker.',
            'delayed' => 'Jobs scheduled for later (delay or retry backoff).',
            'running' => 'Jobs leased to a worker.',
            'failed' => 'Jobs in the failed-jobs store.',
        ];
        foreach ($gauges as $field => $help) {
            $registry->callbackGauge(
                'nimbus_queue_' . $field,
                $help,
                fn (): array => array_map(
                    static fn (QueueCounts $counts): int => match ($field) {
                        'pending' => $counts->pending,
                        'delayed' => $counts->delayed,
                        'running' => $counts->running,
                        default => $counts->failed,
                    },
                    $this->scrapeCounts($field === 'pending'),
                ),
                'queue',
            );
        }
    }

    /** @internal */
    public function find(string $queue): ?InspectableQueue
    {
        return $this->queues[$queue]['queue'] ?? null;
    }

    /**
     * @param bool $fresh Read the queues again (the first gauge of a scrape).
     * @return array<string, QueueCounts>
     */
    private function scrapeCounts(bool $fresh): array
    {
        $now = ($this->clock)();
        if ($fresh || $this->scrape === null || $this->scrape['at'] !== $now) {
            $counts = [];
            foreach ($this->queues as $name => $entry) {
                $counts[$name] = $entry['queue']->counts($now);
            }
            $this->scrape = ['at' => $now, 'counts' => $counts];
        }
        return $this->scrape['counts'];
    }

    /** @return array{window: int, processed: int, failed: int, perMinute: float, avgMs: ?float, series: list<array{t: int, processed: int, failed: int, avgMs: ?float}>} */
    private function throughput(string $queue, int $now): array
    {
        $minutes = $this->stats?->series($queue, $now) ?? self::emptySeries($now);
        $processed = 0;
        $failed = 0;
        $milliseconds = 0;
        $series = [];
        foreach ($minutes as $minute) {
            $processed += $minute['processed'];
            $failed += $minute['failed'];
            $milliseconds += $minute['ms'];
            $series[] = [
                't' => $minute['t'],
                'processed' => $minute['processed'],
                'failed' => $minute['failed'],
                'avgMs' => self::average($minute['ms'], $minute['processed']),
            ];
        }
        return [
            'window' => QueueStats::WINDOW_MINUTES * 60,
            'processed' => $processed,
            'failed' => $failed,
            'perMinute' => round($processed / QueueStats::WINDOW_MINUTES, 2),
            'avgMs' => self::average($milliseconds, $processed),
            'series' => $series,
        ];
    }

    /** @return list<array{t: int, processed: int, failed: int, ms: int}> */
    private static function emptySeries(int $now): array
    {
        $current = $now - $now % 60;
        $series = [];
        for ($minute = $current - (QueueStats::WINDOW_MINUTES - 1) * 60; $minute <= $current; $minute += 60) {
            $series[] = ['t' => $minute, 'processed' => 0, 'failed' => 0, 'ms' => 0];
        }
        return $series;
    }

    private static function average(int $milliseconds, int $runs): ?float
    {
        return $runs > 0 ? round($milliseconds / $runs, 1) : null;
    }

    /** @return array{id: string, name: ?string, attempts: int, maxAttempts: ?int, availableAt: ?int, leaseUntil: ?int, failure: ?string, failedAt: ?int} */
    private static function queuedRow(QueuedJob $job): array
    {
        return [
            'id' => $job->id,
            'name' => $job->name,
            'attempts' => $job->attempts,
            'maxAttempts' => $job->maximumAttempts,
            'availableAt' => $job->availableAt,
            'leaseUntil' => $job->leaseUntil,
            'failure' => $job->lastFailureClass,
            'failedAt' => null,
        ];
    }

    /**
     * The payload is not returned: only the job name, read from the head of the JobCodec
     * envelope by {@see JobCodec::nameOf()} without decoding the rest.
     *
     * @return array{id: string, name: ?string, attempts: int, maxAttempts: ?int, availableAt: ?int, leaseUntil: ?int, failure: ?string, failedAt: ?int}
     */
    private static function failedRow(FailedJob $job): array
    {
        return [
            'id' => $job->id,
            'name' => JobCodec::nameOf(substr($job->payload, 0, 192)),
            'attempts' => $job->attempts,
            'maxAttempts' => null,
            'availableAt' => null,
            'leaseUntil' => null,
            'failure' => $job->failureClass,
            'failedAt' => $job->failedAt,
        ];
    }

    private static function driverOf(InspectableQueue $queue): string
    {
        if ($queue instanceof DatabaseJobQueue) {
            return 'database';
        }
        $class = $queue::class;
        return substr($class, (int) strrpos('\\' . $class, '\\')) === 'RedisJobQueue' ? 'redis' : 'other';
    }
}
