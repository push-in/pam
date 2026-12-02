<?php

declare(strict_types=1);

namespace Nimbus\Jobs;

/** Job counts of one queue at one instant. */
final readonly class QueueCounts
{
    public function __construct(
        public int $pending,
        public int $delayed,
        public int $running,
        public int $failed,
    ) {
    }
}
