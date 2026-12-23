<?php

declare(strict_types=1);

namespace Nimbus\Jobs;

/** Where a job sits in a durable queue, as seen by InspectableQueue. */
enum QueuedJobState: string
{
    /** Available now, waiting for a worker. */
    case Pending = 'pending';

    /** Scheduled for later (a delay or a retry backoff). */
    case Delayed = 'delayed';

    /** Leased to a worker. */
    case Running = 'running';
}
