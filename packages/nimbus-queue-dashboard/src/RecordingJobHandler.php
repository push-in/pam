<?php

declare(strict_types=1);

namespace Nimbus\QueueDashboard;

use Nimbus\Jobs\JobHandler;
use Nimbus\Jobs\JobOutcome;

/**
 * Wraps a job handler and records each run (duration and whether it completed) in
 * {@see QueueStats} for one queue. A run counts as failed when the handler throws or
 * returns `Retry` or `DeadLetter`. The handler's result and exceptions pass through.
 */
final readonly class RecordingJobHandler implements JobHandler
{
    /** @var \Closure(object): JobOutcome */
    private \Closure $handler;

    /** @param JobHandler|callable(object): JobOutcome $handler */
    public function __construct(
        JobHandler|callable $handler,
        private QueueStats $stats,
        private string $queue,
    ) {
        $this->handler = $handler instanceof JobHandler ? $handler->handle(...) : \Closure::fromCallable($handler);
    }

    public function handle(object $job): JobOutcome
    {
        $startedAt = hrtime(true);
        $failed = true;
        try {
            $outcome = ($this->handler)($job);
            $failed = $outcome !== JobOutcome::Complete;
            return $outcome;
        } finally {
            $this->stats->record($this->queue, $failed, (hrtime(true) - $startedAt) / 1e6);
        }
    }
}
