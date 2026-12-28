<?php

declare(strict_types=1);

namespace Nimbus\Mail;

use Nimbus\Notifications\Mail\MailMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** Recipients chosen with `Mailer::to()`, waiting for the message. */
final readonly class PendingMail
{
    /** @param list<Address> $to */
    public function __construct(private Mailer $mailer, private array $to)
    {
    }

    public function send(Email|MailMessage $message): void
    {
        $this->mailer->send($this->addressed($message), $this->to);
    }

    /** Sends the message from the job worker (`Mailer::queue()`). */
    public function queue(Email|MailMessage $message): void
    {
        $this->mailer->queue($this->addressed($message), $this->to);
    }

    /** Sends the message from the job worker after the delay (`Mailer::later()`). */
    public function later(\DateInterval|\DateTimeInterface|int $delay, Email|MailMessage $message): void
    {
        $this->mailer->later($delay, $this->addressed($message), $this->to);
    }

    private function addressed(Email|MailMessage $message): Email|MailMessage
    {
        if ($message instanceof Email) {
            $message->to(...$this->to);
        }
        return $message;
    }
}
