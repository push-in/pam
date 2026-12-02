<?php

declare(strict_types=1);

namespace Nimbus\Jobs;

/**
 * A job waiting or running in a durable queue. `$name` is the job name from the
 * payload envelope (SerializableJob::jobName()), or null when the payload cannot be
 * read; the payload itself is not exposed. `$leaseUntil` is set for running jobs only;
 * `$availableAt` is 0 when the driver does not keep it (Redis, for running jobs).
 */
final readonly class QueuedJob
{
    public function __construct(
        public string $id,
        public string $queue,
        public ?string $name,
        public QueuedJobState $state,
        public int $attempts,
        public int $maximumAttempts,
        public int $availableAt,
        public ?int $leaseUntil,
        public ?string $lastFailureClass,
    ) {
    }
}
