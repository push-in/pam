<?php

declare(strict_types=1);

namespace Nimbus\Jobs;

/**
 * Read access to a durable queue for dashboards and metrics: counts by state and
 * the jobs waiting or running, without reserving or changing them. Every method
 * is a bounded read (counts and at most `$limit` rows).
 */
interface InspectableQueue extends FailedJobRepository
{
    /** The queue name this instance serves. */
    public function name(): string;

    /** Counts of the queue at `$now` (seconds since the epoch). */
    public function counts(int $now): QueueCounts;

    /**
     * Jobs of one state, oldest first: `Pending` (available at or before `$now`),
     * `Delayed` (available after `$now`) or `Running` (leased to a worker).
     *
     * @param int $limit 1 to 1,000; anything else throws InvalidArgumentException.
     * @return list<QueuedJob>
     */
    public function jobs(QueuedJobState $state, int $now, int $limit = 50): array;
}
