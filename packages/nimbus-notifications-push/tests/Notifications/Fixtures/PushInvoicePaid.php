<?php

declare(strict_types=1);

namespace Nimbus\Tests\Notifications\Fixtures;

use Nimbus\Notifications\Notifiable;
use Nimbus\Notifications\Notification;
use Nimbus\Notifications\Push\PushMessage;

final class PushInvoicePaid extends Notification
{
    /** @param list<string> $channels */
    public function __construct(public readonly int $amountInCents, private readonly array $channels = ['push'])
    {
    }

    public function via(Notifiable $notifiable): array
    {
        return $this->channels;
    }

    public function toPush(Notifiable $notifiable): PushMessage
    {
        return PushMessage::make('Invoice paid', 'Payment received')->data(['invoice' => 1, 'paid' => true])->badge(2);
    }

    public function type(): string
    {
        return 'invoice.paid';
    }
}
