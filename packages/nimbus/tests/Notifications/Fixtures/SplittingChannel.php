<?php

declare(strict_types=1);

namespace Nimbus\Tests\Notifications\Fixtures;

use Nimbus\Notifications\Notifiable;
use Nimbus\Notifications\Notification;
use Nimbus\Notifications\NotificationChannel;
use Nimbus\Notifications\NotificationDeliveryException;
use Nimbus\Notifications\SplitsDeliveries;

/** Prepares one payload for the inboxes `a`, `b` and `c`, split into one part per inbox. */
final class SplittingChannel implements NotificationChannel, SplitsDeliveries
{
    /** @var list<array<string, mixed>> */
    public array $delivered = [];

    /** @var array<string, int> Retryable failures left per inbox. */
    public array $failures = [];

    public function prepare(Notifiable $notifiable, Notification $notification, string $id): array
    {
        return ['id' => $id, 'inboxes' => ['a', 'b', 'c']];
    }

    public function split(array $payload): array
    {
        $inboxes = is_array($payload['inboxes'] ?? null) ? $payload['inboxes'] : [];
        return array_map(static fn (mixed $inbox): array => ['inboxes' => [$inbox]] + $payload, array_values($inboxes));
    }

    public function deliver(array $payload): void
    {
        $inboxes = is_array($payload['inboxes'] ?? null) ? $payload['inboxes'] : [];
        foreach ($inboxes as $inbox) {
            $inbox = is_string($inbox) ? $inbox : '';
            if (($this->failures[$inbox] ?? 0) > 0) {
                $this->failures[$inbox]--;
                throw new NotificationDeliveryException("Inbox {$inbox} is busy.");
            }
        }
        $this->delivered[] = $payload;
    }
}
