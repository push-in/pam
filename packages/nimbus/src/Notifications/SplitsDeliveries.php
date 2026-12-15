<?php

declare(strict_types=1);

namespace Nimbus\Notifications;

/**
 * A channel whose prepared payload holds independent deliveries, such as one per device.
 * `Notifier::sendLater()` queues one `SendNotificationJob` per part, so a retry or a dead
 * letter only repeats the part that failed. `send()` still delivers the whole payload.
 */
interface SplitsDeliveries
{
    /**
     * @param array<string, mixed> $payload What the channel's `prepare()` returned.
     * @return list<array<string, mixed>> Payloads its `deliver()` accepts, one per job.
     */
    public function split(array $payload): array;
}
