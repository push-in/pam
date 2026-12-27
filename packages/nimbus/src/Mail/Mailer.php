<?php

declare(strict_types=1);

namespace Nimbus\Mail;

use Nimbus\Jobs\JobDispatcher;
use Nimbus\Notifications\Mail\MailChannel;
use Nimbus\Notifications\Mail\MailMessage;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Sends e-mail outside notifications through symfony/mailer: a `MailMessage` (the same
 * builder notifications use) or a Symfony `Email`.
 *
 * ```php
 * $mailer->to('ana@example.com')->send(MailMessage::make()->subject('Welcome')->line('Hi!'));
 * $mailer->to('ana@example.com')->queue($message);       // sent by the job worker
 * $mailer->to('ana@example.com')->later(600, $message);  // in ten minutes
 * ```
 *
 * Bind one in the container; `Mail::fake()` in tests replaces it with one over a `MailFake`.
 * `queue()` and `later()` need a `JobDispatcher` and a worker that runs `SendQueuedMail`.
 */
final readonly class Mailer
{
    public function __construct(
        private TransportInterface $transport,
        private string $fromAddress,
        private string $fromName = '',
        private ?JobDispatcher $jobs = null,
    ) {
        if ($fromAddress === '') {
            throw new \InvalidArgumentException('The mail from address is required.');
        }
    }

    /**
     * Reads the same variables as `MailChannel::fromEnvironment()`.
     *
     * @param array<string, string>|null $environment Defaults to getenv().
     * @param JobDispatcher|null $jobs The queue for `queue()` and `later()`.
     */
    public static function fromEnvironment(?array $environment = null, ?JobDispatcher $jobs = null): self
    {
        $environment ??= getenv();
        $from = $environment['MAIL_FROM_ADDRESS'] ?? '';
        if ($from === '') {
            throw new \RuntimeException('MAIL_FROM_ADDRESS must be set.');
        }
        return new self(Transport::fromDsn(MailChannel::dsn($environment)), $from, $environment['MAIL_FROM_NAME'] ?? '', $jobs);
    }

    public function transport(): TransportInterface
    {
        return $this->transport;
    }

    /** The same mailer over another transport, such as a recording or fake one. */
    public function withTransport(TransportInterface $transport): self
    {
        return new self($transport, $this->fromAddress, $this->fromName, $this->jobs);
    }

    /** The same mailer queueing `queue()` and `later()` mail on another dispatcher. */
    public function withJobs(JobDispatcher $jobs): self
    {
        return new self($this->transport, $this->fromAddress, $this->fromName, $jobs);
    }

    /** The notification channel over this mailer's transport and sender. */
    public function channel(): MailChannel
    {
        return new MailChannel($this->transport, $this->fromAddress, $this->fromName);
    }

    /** @param string|list<string>|array<string, string> $addresses An address, a list or an `address => name` map. */
    public function to(string|array $addresses): PendingMail
    {
        return new PendingMail($this, self::addresses($addresses));
    }

    /**
     * Sends an Email as is (adding the default sender when it has none), or a MailMessage
     * to the given recipients.
     *
     * @param list<Address> $to
     * @throws TransportExceptionInterface
     */
    public function send(Email|MailMessage $message, array $to = []): void
    {
        $email = $message instanceof Email ? $message : $this->email($message, $to);
        if ($email->getFrom() === []) {
            $email->from(new Address($this->fromAddress, $this->fromName));
        }
        $this->transport->send($email);
    }

    /**
     * Queues the message for the job worker instead of talking to the transport now: a
     * `SendQueuedMail` job with the whole message, sent later by `send()`. The message is
     * checked and encoded here, so a mail that cannot be queued fails in the caller. Over a
     * `MailFake` (`Mail::fake()`), the mail is recorded as queued instead.
     *
     * @param list<Address> $to Recipients of a MailMessage, as in send().
     * @throws \LogicException When no JobDispatcher was given.
     * @throws \InvalidArgumentException|\LengthException When the message cannot be queued.
     */
    public function queue(Email|MailMessage $message, array $to = []): void
    {
        $this->enqueue($message, $to, 0);
    }

    /**
     * Like queue(), sent after a delay: seconds, an interval or a moment (a past moment sends
     * as soon as a worker is free).
     *
     * @param list<Address> $to
     * @throws \LogicException When no JobDispatcher was given.
     * @throws \InvalidArgumentException|\LengthException When the delay is negative or the message cannot be queued.
     */
    public function later(\DateInterval|\DateTimeInterface|int $delay, Email|MailMessage $message, array $to = []): void
    {
        $this->enqueue($message, $to, self::delaySeconds($delay));
    }

    /** @param list<Address> $to */
    private function enqueue(Email|MailMessage $message, array $to, int $delaySeconds): void
    {
        $job = SendQueuedMail::of($message instanceof Email ? $message : $this->email($message, $to));
        if ($this->transport instanceof MailFake) {
            $this->transport->recordQueued($job->email(), $delaySeconds);
            return;
        }
        if ($this->jobs === null) {
            throw new \LogicException('Queued mail needs a Nimbus\\Jobs\\JobDispatcher: pass one to the Mailer.');
        }
        $this->jobs->dispatch($job, delaySeconds: $delaySeconds);
    }

    private static function delaySeconds(\DateInterval|\DateTimeInterface|int $delay): int
    {
        if (is_int($delay)) {
            if ($delay < 0) {
                throw new \InvalidArgumentException('The mail delay cannot be negative.');
            }
            return $delay;
        }
        $now = time();
        if ($delay instanceof \DateTimeInterface) {
            return max(0, $delay->getTimestamp() - $now);
        }
        $seconds = (new \DateTimeImmutable('@' . $now))->add($delay)->getTimestamp() - $now;
        if ($seconds < 0) {
            throw new \InvalidArgumentException('The mail delay cannot be negative.');
        }
        return $seconds;
    }

    /** @param list<Address> $to */
    private function email(MailMessage $message, array $to): Email
    {
        if ($to === []) {
            throw new \InvalidArgumentException('A mail message needs at least one recipient: use to().');
        }
        $payload = $message->toArray();
        $email = (new Email())
            ->subject($message->getSubject())
            ->text($message->renderText())
            ->html($message->renderHtml())
            ->to(...$to);
        if ($payload['from'] !== null) {
            $email->from(new Address($payload['from']['address'], $payload['from']['name']));
        }
        if ($payload['cc'] !== []) {
            $email->cc(...$payload['cc']);
        }
        if ($payload['bcc'] !== []) {
            $email->bcc(...$payload['bcc']);
        }
        if ($payload['reply_to'] !== []) {
            $email->replyTo(...$payload['reply_to']);
        }
        return $email;
    }

    /**
     * @param string|list<string>|array<string, string> $addresses
     * @return list<Address>
     */
    private static function addresses(string|array $addresses): array
    {
        if (is_string($addresses)) {
            return [new Address($addresses)];
        }
        $list = [];
        foreach ($addresses as $key => $value) {
            $list[] = is_string($key) ? new Address($key, $value) : new Address($value);
        }
        return $list;
    }
}
