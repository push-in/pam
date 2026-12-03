<?php

declare(strict_types=1);

namespace Nimbus\Tests\Notifications\Fixtures;

use Nimbus\Notifications\Notifiable;
use Nimbus\Notifications\Notification;
use Nimbus\Notifications\Webhook\WebhookMessage;

final class WebhookInvoicePaid extends Notification
{
    /** @param list<string> $channels */
    public function __construct(public readonly int $amountInCents, private readonly array $channels = ['webhook'])
    {
    }

    public function via(Notifiable $notifiable): array
    {
        return $this->channels;
    }

    public function toWebhook(Notifiable $notifiable): WebhookMessage
    {
        return WebhookMessage::make(['amount_in_cents' => $this->amountInCents])->event('invoice.paid');
    }

    public function type(): string
    {
        return 'invoice.paid';
    }
}
