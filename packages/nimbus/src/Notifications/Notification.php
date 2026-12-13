<?php

declare(strict_types=1);

namespace Nimbus\Notifications;

use Nimbus\Notifications\Mail\MailMessage;

/**
 * A message for one or more notifiables. `via()` names the channels; each channel
 * renders the notification with its `to*()` method. The core channels are `mail` and
 * `database`; the `push` (`toPush()`) and `webhook` (`toWebhook()`) channels come with
 * pushinbr/nimbus-notifications-push and pushinbr/nimbus-notifications-webhook.
 */
abstract class Notification
{
    /** @return list<string> Channel names such as `mail`, `push`, `database` and `webhook`. */
    abstract public function via(Notifiable $notifiable): array;

    public function toMail(Notifiable $notifiable): MailMessage
    {
        throw self::notRenderable('mail', 'toMail');
    }

    /** @return array<string, mixed> JSON-serializable data stored in the notifications table. */
    public function toDatabase(Notifiable $notifiable): array
    {
        throw self::notRenderable('database', 'toDatabase');
    }

    /** Stable type stored by the database channel and sent as the webhook event. */
    public function type(): string
    {
        // An anonymous class name holds a NUL and the path of the file that declares it: keep the
        // part before it ("Nimbus\Notifications\Notification@anonymous").
        $class = static::class;
        $nul = strpos($class, "\0");
        return $nul === false ? $class : substr($class, 0, $nul);
    }

    /** Delivery attempts of each queued channel job. */
    public function maximumAttempts(): int
    {
        return 3;
    }

    /** Default delay of `sendLater()`. */
    public function delaySeconds(): int
    {
        return 0;
    }

    /** The error of a channel whose `to*()` method the notification does not implement. */
    public static function notRenderable(string $channel, string $method): \LogicException
    {
        return new \LogicException(sprintf(
            'The notification is sent through the %s channel but does not implement %s().',
            $channel,
            $method,
        ));
    }
}
