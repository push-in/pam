<?php

declare(strict_types=1);

namespace Nimbus\Testing;

use Nimbus\Broadcasting\BroadcastFake;

/**
 * `fakeBroadcasts()` for a `Nimbus\Testing\TestCase` (it lived in TestCase until Nimbus 0.7).
 */
// @phpstan-ignore trait.unused (used by application tests, outside the analysed paths)
trait FakesBroadcasts
{
    protected function fakeBroadcasts(): BroadcastFake
    {
        return Broadcast::fake();
    }
}
