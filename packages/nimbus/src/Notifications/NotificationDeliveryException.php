<?php

declare(strict_types=1);

namespace Nimbus\Notifications;

/**
 * A failed delivery. Retryable failures (timeouts, 429, 5xx) are retried by the job queue;
 * permanent ones are dead-lettered. `$status` is the HTTP status the endpoint answered, when
 * there was one, so a channel can keep it out of the message and still give it to the logs.
 */
final class NotificationDeliveryException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable = true,
        ?\Throwable $previous = null,
        public readonly ?int $status = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function permanent(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, false, $previous);
    }
}
