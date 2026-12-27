<?php

declare(strict_types=1);

namespace Nimbus\Mail;

use Nimbus\Jobs\SerializableJob;
use Symfony\Component\Mime\Email;

/**
 * The job of `Mailer::queue()` and `Mailer::later()`: the whole message (headers, bodies and
 * attachments) as JSON, sent by the job worker through the container's `Mailer`. Register it
 * in the application's `JobCodec` and run it with `InvokableJobHandler` over the container.
 * A transport failure throws, so the worker retries it and finally dead-letters it with the
 * message intact.
 */
final readonly class SendQueuedMail implements SerializableJob
{
    /** The `JobCodec` envelope limit; checked here too, so a fake or in-memory queue refuses the same mail. */
    private const int MAXIMUM_BYTES = 65_536;

    /** @param array<string, mixed> $message */
    private function __construct(private array $message)
    {
    }

    /**
     * @throws \InvalidArgumentException When the message cannot be queued (no recipient, no body, a custom part).
     * @throws \LengthException When the encoded message (attachments included) exceeds about 64 KiB.
     */
    public static function of(Email $email): self
    {
        $message = EmailPayload::encode($email);
        $size = strlen(json_encode($message, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES)) + 64;
        if ($size > self::MAXIMUM_BYTES) {
            throw new \LengthException(sprintf(
                'The queued mail takes %d bytes encoded, over the 64 KiB job limit: queue a job that attaches the file from storage instead.',
                $size,
            ));
        }
        return new self($message);
    }

    /** A new copy of the queued message, as the worker will send it. */
    public function email(): Email
    {
        return EmailPayload::decode($this->message);
    }

    public static function jobName(): string
    {
        return 'nimbus.mail';
    }

    public function toJobPayload(): array
    {
        return ['message' => $this->message];
    }

    public static function fromJobPayload(array $payload): self
    {
        $message = $payload['message'] ?? null;
        if (array_keys($payload) !== ['message'] || !is_array($message)) {
            throw new \UnexpectedValueException('Queued mail job payload is invalid.');
        }
        /** @var array<string, mixed> $message */
        EmailPayload::decode($message);
        return new self($message);
    }

    public function handle(Mailer $mailer): void
    {
        $mailer->send($this->email());
    }
}
