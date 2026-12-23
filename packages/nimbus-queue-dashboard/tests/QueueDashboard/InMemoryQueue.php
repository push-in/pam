<?php

declare(strict_types=1);

namespace Nimbus\Tests\QueueDashboard;

use Nimbus\Jobs\FailedJob;
use Nimbus\Jobs\InspectableQueue;
use Nimbus\Jobs\QueueCounts;
use Nimbus\Jobs\QueuedJob;
use Nimbus\Jobs\QueuedJobState;

/** An InspectableQueue double: jobs and failed jobs are plain arrays the test fills. */
final class InMemoryQueue implements InspectableQueue
{
    /** @var list<QueuedJob> */
    public array $jobs = [];
    /** @var array<string, FailedJob> */
    public array $failedJobs = [];
    /** @var list<string> */
    public array $retried = [];
    public int $countCalls = 0;
    /** @var list<int> The `$limit` of every failed() call. */
    public array $failedLimits = [];
    /** When true, retryFailed() and forgetFailed() leave every job in place and return false. */
    public bool $stuck = false;

    public function __construct(private readonly string $name = 'default')
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function counts(int $now): QueueCounts
    {
        $this->countCalls++;
        $by = ['pending' => 0, 'delayed' => 0, 'running' => 0];
        foreach ($this->jobs as $job) {
            $by[$this->stateOf($job, $now)->value]++;
        }
        return new QueueCounts($by['pending'], $by['delayed'], $by['running'], count($this->failedJobs));
    }

    public function jobs(QueuedJobState $state, int $now, int $limit = 50): array
    {
        $jobs = array_values(array_filter($this->jobs, fn (QueuedJob $job): bool => $this->stateOf($job, $now) === $state));
        return array_slice($jobs, 0, $limit);
    }

    public function failed(int $limit = 100): array
    {
        $this->failedLimits[] = $limit;
        return array_slice(array_values($this->failedJobs), 0, $limit);
    }

    public function retryFailed(string $id): bool
    {
        if ($this->stuck || !isset($this->failedJobs[$id])) {
            return false;
        }
        unset($this->failedJobs[$id]);
        $this->retried[] = $id;
        return true;
    }

    public function forgetFailed(string $id): bool
    {
        if ($this->stuck || !isset($this->failedJobs[$id])) {
            return false;
        }
        unset($this->failedJobs[$id]);
        return true;
    }

    public function addJob(string $id, ?string $name, int $availableAt, ?int $leaseUntil = null, int $attempts = 0, ?string $failure = null): void
    {
        $this->jobs[] = new QueuedJob($id, $this->name, $name, QueuedJobState::Pending, $attempts, 3, $availableAt, $leaseUntil, $failure);
    }

    public function addFailed(string $id, string $payload, int $failedAt, ?string $failure = 'RuntimeException'): void
    {
        $this->failedJobs[$id] = new FailedJob($id, $this->name, $payload, 3, $failure, $failedAt);
    }

    private function stateOf(QueuedJob $job, int $now): QueuedJobState
    {
        if ($job->leaseUntil !== null) {
            return QueuedJobState::Running;
        }
        return $job->availableAt > $now ? QueuedJobState::Delayed : QueuedJobState::Pending;
    }
}
