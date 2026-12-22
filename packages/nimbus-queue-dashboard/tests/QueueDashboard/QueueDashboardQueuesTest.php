<?php

declare(strict_types=1);

namespace Nimbus\Tests\QueueDashboard;

use Arcano\ORM\ORM;
use Nimbus\App;
use Nimbus\Auth\Gate;
use Nimbus\Auth\Principal;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\Cache\MemoryStore;
use Nimbus\Jobs\DatabaseJobQueue;
use Nimbus\Jobs\InspectableQueue;
use Nimbus\Jobs\JobCodec;
use Nimbus\Jobs\JobOutcome;
use Nimbus\Jobs\JobQueue;
use Nimbus\Jobs\JobRunResult;
use Nimbus\Jobs\JobWorker;
use Nimbus\QueueDashboard\QueueApi;
use Nimbus\QueueDashboard\QueueDashboard;
use Nimbus\QueueDashboard\QueueStats;
use Nimbus\Jobs\RedisJobQueue;
use Nimbus\Testing\TestCase;
use Nimbus\Tests\Jobs\QueueDatabase;
use Nimbus\Tests\Jobs\ReportJob;
use Nimbus\Tests\Jobs\ReportJobFailure;
use Nimbus\Tests\Redis\SocketConnection;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The dashboard over the two real drivers: DatabaseJobQueue on SQLite and RedisJobQueue
 * (set NIMBUS_TEST_REDIS=host:port). Jobs run through a JobWorker, so the counts, lists,
 * throughput, retry and forget are those of the queue, not of a double.
 */
#[CoversClass(QueueDashboard::class)]
#[CoversClass(QueueApi::class)]
final class QueueDashboardQueuesTest extends TestCase
{
    private const int START = 1_733_150_400;

    private int $now = self::START;
    private ?QueueDatabase $database = null;
    private ?SocketConnection $redis = null;
    private string $prefix = '';
    /** @var array<int, true> Report ids whose job throws. */
    private array $failing = [];
    /** @var list<int> */
    private array $ran = [];
    private QueueStats $stats;
    private JobQueue&InspectableQueue $queue;
    private QueueDashboard $dashboard;

    public function testTheDatabaseQueue(): void
    {
        $this->scenario('database');
    }

    public function testTheRedisQueue(): void
    {
        $this->scenario('redis');
    }

    /** The queue exists before the application, which mounts the dashboard on it. */
    protected function setUp(): void
    {
        if ($this->name() === 'testTheDatabaseQueue') {
            if (!class_exists(ORM::class)) {
                self::markTestSkipped('pushinbr/arcano is not installed.');
            }
            $this->database = QueueDatabase::create();
            $this->queue = new DatabaseJobQueue($this->database->databases, self::codec(), 'reports', clock: $this->clock());
        } else {
            $host = getenv('NIMBUS_TEST_REDIS');
            if (!is_string($host) || $host === '') {
                self::markTestSkipped('Set NIMBUS_TEST_REDIS=host:port to run against Redis.');
            }
            $this->redis = new SocketConnection($host);
            $this->prefix = 'nimbus:test:' . bin2hex(random_bytes(6)) . ':';
            $this->queue = new RedisJobQueue($this->redis, self::codec(), 'reports', $this->prefix, $this->clock());
        }
        $this->stats = new QueueStats(new MemoryStore(), clock: $this->clock());
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->database?->drop();
        $this->database = null;
        if ($this->redis !== null) {
            $keys = $this->redis->command(['KEYS', $this->prefix . '*']);
            if (is_array($keys) && $keys !== []) {
                $this->redis->command(['DEL', ...array_values(array_filter($keys, is_string(...)))]);
            }
            $this->redis = null;
        }
        parent::tearDown();
    }

    protected function createApplication(): App
    {
        $app = new App(false);
        $gate = $app->container()->get(Gate::class);
        self::assertInstanceOf(Gate::class, $gate);
        $gate->define(QueueDashboard::VIEW, static fn (Principal $user): bool => in_array($user->identifier(), ['viewer', 'admin'], true));
        $gate->define(QueueDashboard::MANAGE, static fn (Principal $user): bool => $user->identifier() === 'admin');
        $this->dashboard = (new QueueDashboard($gate, $this->stats, $this->clock()))->queue($this->queue);
        $this->dashboard->mount($app, '/queues');
        return $app;
    }

    private function scenario(string $driver): void
    {
        $queue = $this->queue;
        $worker = new JobWorker($queue, $this->dashboard->recording($this->handler(...), 'reports'), leaseSeconds: 30);

        // One job that completes, one that fails on its only attempt, one delayed by a minute.
        // A second apart: jobs available in the same second have no defined order.
        $queue->dispatch(new ReportJob(1));
        $this->now++;
        $this->failing[2] = true;
        $failedId = $queue->dispatch(new ReportJob(2), maximumAttempts: 1)->id;
        $delayedId = $queue->dispatch(new ReportJob(3), delaySeconds: 60)->id;
        self::assertSame(JobRunResult::Completed, $worker->runOne($this->now));
        self::assertSame(JobRunResult::DeadLettered, $worker->runOne($this->now));
        self::assertSame(JobRunResult::Idle, $worker->runOne($this->now), 'The delayed job is not available yet.');
        $this->stats->flush();

        $overview = $this->as('viewer')->getJson('/queues')->assertOk();
        $overview->assertJsonPath('queues.0.name', 'reports');
        $overview->assertJsonPath('queues.0.driver', $driver);
        $overview->assertJsonPath('queues.0.counts', ['pending' => 0, 'delayed' => 1, 'running' => 0, 'failed' => 1]);
        $overview->assertJsonPath('queues.0.throughput.processed', 2);
        $overview->assertJsonPath('queues.0.throughput.failed', 1);
        $overview->assertJsonPath('canManage', false);

        $failed = $this->as('viewer')->getJson('/queues/reports/jobs?state=failed')->assertOk();
        $failed->assertJsonCount(1, 'data');
        $failed->assertJsonPath('data.0.id', $failedId);
        $failed->assertJsonPath('data.0.name', 'reports.send');
        $failed->assertJsonPath('data.0.failure', ReportJobFailure::class);
        self::assertStringNotContainsString('reportId', $failed->body(), 'No payload leaves the queue.');
        $delayed = $this->as('viewer')->getJson('/queues/reports/jobs?state=delayed')->assertOk();
        $delayed->assertJsonPath('data.0.id', $delayedId);
        $delayed->assertJsonPath('data.0.name', 'reports.send');
        $delayed->assertJsonPath('data.0.availableAt', self::START + 61);
        self::assertStringNotContainsString('reportId', $delayed->body());

        // A viewer cannot change the queue; a manager retries the failed job, which runs again.
        $this->as('viewer')->postJson("/queues/reports/failed/{$failedId}/retry")->assertForbidden();
        $this->as('admin')->postJson("/queues/reports/failed/{$failedId}/retry")->assertOk()->assertExactJson(['retried' => 1]);
        $this->as('admin')->getJson('/queues')->assertJsonPath('queues.0.counts', ['pending' => 1, 'delayed' => 1, 'running' => 0, 'failed' => 0]);
        unset($this->failing[2]);
        self::assertSame(JobRunResult::Completed, $worker->runOne($this->now));
        self::assertSame([1, 2, 2], $this->ran);

        // A job that is running shows as running, with its lease, until it ends.
        $this->now += 61;
        $running = $queue->reserve($this->now, 30);
        self::assertNotNull($running);
        $this->as('viewer')->getJson('/queues')->assertJsonPath('queues.0.counts', ['pending' => 0, 'delayed' => 0, 'running' => 1, 'failed' => 0]);
        $this->as('viewer')->getJson('/queues/reports/jobs?state=running')->assertJsonPath('data.0.leaseUntil', $this->now + 30);
        $queue->complete($running);

        // Forget removes a failed job for good.
        $this->failing[4] = true;
        $forgetId = $queue->dispatch(new ReportJob(4), maximumAttempts: 1)->id;
        self::assertSame(JobRunResult::DeadLettered, $worker->runOne($this->now));
        $this->as('admin')->deleteJson("/queues/reports/failed/{$forgetId}")->assertOk()->assertExactJson(['forgotten' => 1]);
        $this->as('admin')->postJson("/queues/reports/failed/{$forgetId}/retry")->assertNotFound();
        $this->as('admin')->getJson('/queues')->assertJsonPath('queues.0.counts', ['pending' => 0, 'delayed' => 0, 'running' => 0, 'failed' => 0]);

        // Bulk retry of every failed job, through the batched `all` path.
        foreach ([5, 6, 7] as $report) {
            $this->now++;
            $this->failing[$report] = true;
            $queue->dispatch(new ReportJob($report), maximumAttempts: 1);
            self::assertSame(JobRunResult::DeadLettered, $worker->runOne($this->now));
        }
        $this->as('admin')->postJson('/queues/reports/failed/retry', ['all' => true])->assertOk()->assertExactJson(['retried' => 3]);
        $this->as('admin')->getJson('/queues')->assertJsonPath('queues.0.counts', ['pending' => 3, 'delayed' => 0, 'running' => 0, 'failed' => 0]);
    }

    private function handler(object $job): JobOutcome
    {
        self::assertInstanceOf(ReportJob::class, $job);
        $this->ran[] = $job->reportId;
        if (isset($this->failing[$job->reportId])) {
            throw new ReportJobFailure('report failed');
        }
        return JobOutcome::Complete;
    }

    /** @return \Closure(): int */
    private function clock(): \Closure
    {
        return fn (): int => $this->now;
    }

    private function as(string $user): static
    {
        return $this->actingAs(new TokenPrincipal($user, ['*'], 'test-token'));
    }

    private static function codec(): JobCodec
    {
        return new JobCodec([ReportJob::class]);
    }
}
