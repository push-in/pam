<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mail;

use Nimbus\Container\Container;
use Nimbus\Jobs\DatabaseJobQueue;
use Nimbus\Jobs\InvokableJobHandler;
use Nimbus\Jobs\JobCodec;
use Nimbus\Jobs\JobRunResult;
use Nimbus\Jobs\JobWorker;
use Nimbus\Jobs\MemoryJobDispatcher;
use Nimbus\Jobs\QueuedJobState;
use Nimbus\Jobs\QueueFake;
use Nimbus\Mail\EmailPayload;
use Nimbus\Mail\MailFake;
use Nimbus\Mail\Mailer;
use Nimbus\Mail\PendingMail;
use Nimbus\Mail\SendQueuedMail;
use Nimbus\Notifications\Mail\MailMessage;
use Nimbus\Tests\Jobs\QueueDatabase;
use Nimbus\Tests\Notifications\Fixtures\MemoryMailTransport;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

#[CoversClass(Mailer::class)]
#[CoversClass(PendingMail::class)]
#[CoversClass(SendQueuedMail::class)]
#[CoversClass(EmailPayload::class)]
#[CoversClass(MailFake::class)]
final class QueuedMailTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private ?QueueDatabase $database = null;

    protected function tearDown(): void
    {
        $this->database?->drop();
        $this->database = null;
    }

    public function testQueueDoesNotTouchTheTransportUntilTheWorkerRunsTheJob(): void
    {
        $transport = new class () implements TransportInterface {
            public bool $workerRunning = false;

            /** @var list<Email> */
            public array $sent = [];

            public function send(RawMessage $message, ?Envelope $envelope = null): SentMessage
            {
                if (!$this->workerRunning) {
                    throw new \LogicException('The transport was called in the request.');
                }
                \assert($message instanceof Email);
                $this->sent[] = $message;
                return new SentMessage($message, $envelope ?? Envelope::create($message));
            }

            public function __toString(): string
            {
                return 'guard://';
            }
        };
        $queue = new MemoryJobDispatcher();
        $mailer = new Mailer($transport, 'shop@example.test', 'Shop', $queue);

        $mailer->to('ana@example.test')->queue(MailMessage::make()->subject('Receipt')->line('Paid.'));

        self::assertCount(0, $transport->sent);
        self::assertCount(1, $queue->pending());
        self::assertInstanceOf(SendQueuedMail::class, $queue->pending()[0]->job);

        $transport->workerRunning = true;
        self::assertSame(JobRunResult::Completed, self::worker($queue, $mailer)->runOne());
        [$sent] = $transport->sent + [null];
        self::assertCount(1, $transport->sent);
        self::assertInstanceOf(Email::class, $sent);
        self::assertSame('Receipt', $sent->getSubject());
        self::assertSame(['ana@example.test'], MailFake::addresses($sent));
        self::assertSame('Shop', $sent->getFrom()[0]->getName(), 'the worker adds the default sender');
    }

    public function testTheWorkerSendsTheSameBytesAsSendForAnEmailWithAttachments(): void
    {
        $direct = new MemoryMailTransport();
        (new Mailer($direct, 'shop@example.test', 'Shop'))->to(['ana@example.test' => 'Ana'])->send(self::richEmail());

        $queued = new MemoryMailTransport();
        $this->deliverThroughTheDatabaseQueue($queued, static fn (Mailer $mailer) => $mailer
            ->to(['ana@example.test' => 'Ana'])->queue(self::richEmail()));

        self::assertCount(1, $direct->sent);
        self::assertCount(1, $queued->sent);
        self::assertSame(self::rendered($direct->sent[0]), self::rendered($queued->sent[0]));
        self::assertSame(self::recipients($direct->sent[0]), self::recipients($queued->sent[0]));
        self::assertSame(
            ['ana@example.test', 'copy@example.test', 'audit@example.test'],
            self::recipients($queued->sent[0]),
            'Bcc stays in the envelope',
        );
        $decoded = SendQueuedMail::of(self::richEmail()->to('ana@example.test'))->email()->getAttachments();
        self::assertSame(['attachment', 'inline', 'inline', 'attachment'], array_map(static fn ($part): ?string => $part->getDisposition(), $decoded));
        self::assertSame('quoted-printable', $decoded[3]->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
        self::assertSame("total;\r\nÁgua=7\r\n", $decoded[3]->getBody());
        $attachments = $queued->sent[0]->getAttachments();
        self::assertSame(self::binary(), $attachments[0]->getBody());
        self::assertSame('report.bin', $attachments[0]->getFilename());
        self::assertSame('inline', $attachments[1]->getDisposition());
        self::assertSame('logo@shop.example.test', $attachments[1]->getContentId());
        self::assertSame('ledger-7', $queued->sent[0]->getHeaders()->getHeaderBody('X-Ledger'));
        self::assertSame('2026-11', $queued->sent[0]->getHeaders()->getHeaderParameter('X-Report', 'period'));
        self::assertSame('bounces@shop.example.test', $queued->sent[0]->getReturnPath()?->getAddress());
        self::assertSame(
            Envelope::create($direct->sent[0])->getSender()->toString(),
            Envelope::create($queued->sent[0])->getSender()->toString(),
        );
    }

    public function testAQueuedMailMessageMatchesTheSentOne(): void
    {
        $message = static fn (): MailMessage => MailMessage::make()
            ->subject('Welcome')
            ->greeting('Hi Ana')
            ->line('Your account is ready.')
            ->action('Sign in', 'https://app.example.test/login')
            ->cc('team@example.test')
            ->bcc('audit@example.test')
            ->replyTo('help@example.test');
        $direct = new MemoryMailTransport();
        (new Mailer($direct, 'shop@example.test', 'Shop'))->to(['ana@example.test' => 'Ana'])->send($message());

        $queued = new MemoryMailTransport();
        $this->deliverThroughTheDatabaseQueue($queued, static fn (Mailer $mailer) => $mailer
            ->to(['ana@example.test' => 'Ana'])->queue($message()));

        $sent = $direct->sent[0];
        $delivered = $queued->sent[0];
        foreach ([$sent, $delivered] as $email) {
            $email->date(new \DateTimeImmutable('@' . self::NOW));
            $email->getHeaders()->addIdHeader('Message-ID', 'fixed@example.test');
        }
        self::assertSame(self::rendered($sent), self::rendered($delivered));
        self::assertSame(self::recipients($sent), self::recipients($delivered));
        self::assertSame(['ana@example.test', 'team@example.test', 'audit@example.test'], self::recipients($delivered));
    }

    public function testATextBodyGivenAsAStreamIsQueuedWithItsContent(): void
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, "Line one\nLine two");
        $mailer = new Mailer($fake = new MailFake(), 'shop@example.test');

        $mailer->to('ana@example.test')->queue((new Email())->subject('Stream')->text($stream, 'iso-8859-1'));

        $queued = $fake->queued()[0];
        self::assertSame("Line one\nLine two", $queued->getTextBody());
        self::assertSame('iso-8859-1', $queued->getTextCharset());
    }

    public function testLaterStoresTheDelayInTheDatabaseQueue(): void
    {
        $queue = $this->databaseQueue();
        $mailer = new Mailer(new MemoryMailTransport(), 'shop@example.test', '', $queue);

        $mailer->to('ana@example.test')->later(60, MailMessage::make()->subject('One minute')->line('x'));
        $mailer->to('ana@example.test')->later(new \DateInterval('PT10M'), MailMessage::make()->subject('Ten')->line('x'));
        $mailer->later(0, (new Email())->to('ana@example.test')->subject('Now')->text('x'));

        $delayed = $queue->jobs(QueuedJobState::Delayed, self::NOW);
        self::assertSame([self::NOW + 60, self::NOW + 600], array_map(static fn ($job): int => $job->availableAt, $delayed));
        self::assertSame(['nimbus.mail', 'nimbus.mail'], array_map(static fn ($job): ?string => $job->name, $delayed));
        $pending = $queue->jobs(QueuedJobState::Pending, self::NOW);
        self::assertCount(1, $pending);
        self::assertSame(self::NOW, $pending[0]->availableAt);
    }

    public function testLaterAcceptsAMomentAndRefusesANegativeDelay(): void
    {
        $queue = new QueueFake();
        $mailer = new Mailer(new MemoryMailTransport(), 'shop@example.test', '', $queue);
        $message = static fn (): MailMessage => MailMessage::make()->subject('Later')->line('x');

        $before = time();
        $mailer->to('ana@example.test')->later(new \DateTimeImmutable('@' . ($before + 3_600)), $message());
        $mailer->to('ana@example.test')->later(new \DateTimeImmutable('@' . ($before - 3_600)), $message());
        $after = time();

        $envelopes = $queue->envelopes();
        self::assertGreaterThanOrEqual($before + 3_600, $envelopes[0]->availableAt);
        self::assertLessThanOrEqual($after + 3_600, $envelopes[0]->availableAt);
        self::assertGreaterThanOrEqual($before, $envelopes[1]->availableAt, 'a past moment sends now');
        self::assertLessThanOrEqual($after, $envelopes[1]->availableAt);

        foreach ([-1, (new \DateInterval('PT1M'))] as $delay) {
            if ($delay instanceof \DateInterval) {
                $delay->invert = 1;
            }
            try {
                $mailer->to('ana@example.test')->later($delay, $message());
                self::fail('A negative delay was accepted.');
            } catch (\InvalidArgumentException $refused) {
                self::assertSame('The mail delay cannot be negative.', $refused->getMessage());
            }
        }
        self::assertCount(2, $queue->envelopes());
    }

    public function testAFailingTransportRetriesAndDeadLettersTheIntactMessage(): void
    {
        $transport = new MemoryMailTransport();
        $transport->fail = true;
        $queue = $this->databaseQueue();
        $mailer = new Mailer($transport, 'shop@example.test', '', $queue);
        $mailer->to('ana@example.test')->queue(self::richEmail());
        $worker = self::worker($queue, $mailer);

        self::assertSame(JobRunResult::Retried, $worker->runOne(self::NOW));
        self::assertSame(JobRunResult::Retried, $worker->runOne(self::NOW + 10));
        self::assertSame(JobRunResult::DeadLettered, $worker->runOne(self::NOW + 20));

        $failed = $queue->failed();
        self::assertCount(1, $failed);
        $job = self::codec()->decode($failed[0]->payload);
        self::assertInstanceOf(SendQueuedMail::class, $job);
        $email = $job->email();
        self::assertSame('Monthly report', $email->getSubject());
        self::assertSame(self::binary(), $email->getAttachments()[0]->getBody());

        $transport->fail = false;
        self::assertTrue($queue->retryFailed($failed[0]->id));
        self::assertSame(JobRunResult::Completed, $worker->runOne(self::NOW + 30));
        self::assertSame(self::rendered(self::richEmail()->to('ana@example.test')->from('shop@example.test')), self::rendered($transport->sent[0]));
    }

    public function testTheFakeRecordsQueuedMailWithItsDelayAndSendsNothing(): void
    {
        $fake = new MailFake();
        $mailer = new Mailer($fake, 'shop@example.test');

        $fake->assertNothingQueued();
        $mailer->to('ana@example.test')->queue(MailMessage::make()->subject('Receipt')->line('Paid.'));
        $mailer->to('bia@example.test')->later(300, MailMessage::make()->subject('Reminder')->line('Soon.'));

        $fake->assertNothingSent();
        $fake->assertQueued();
        $fake->assertQueued(null, 2);
        $fake->assertQueued(static fn (Email $email): bool => $email->getSubject() === 'Receipt', 1);
        $fake->assertQueued(static fn (Email $email, int $delay): bool => $email->getSubject() === 'Reminder' && $delay === 300);
        $fake->assertNotQueued(static fn (Email $email): bool => $email->getSubject() === 'Invoice');
        $fake->assertNotQueued(static fn (Email $email, int $delay): bool => $email->getSubject() === 'Receipt' && $delay > 0);
        self::assertSame(['bia@example.test'], MailFake::addresses($fake->queued(static fn (Email $email, int $delay): bool => $delay === 300)[0]));

        $failures = [
            'not queued' => static fn () => $fake->assertQueued(static fn (Email $email): bool => $email->getSubject() === 'Invoice'),
            'wrong count' => static fn () => $fake->assertQueued(static fn (Email $email): bool => $email->getSubject() === 'Receipt', 2),
            'wrong delay' => static fn () => $fake->assertQueued(static fn (Email $email, int $delay): bool => $email->getSubject() === 'Reminder' && $delay === 60),
            'queued' => static fn () => $fake->assertNotQueued(static fn (Email $email): bool => $email->getSubject() === 'Receipt'),
            'anything queued' => static fn () => $fake->assertNotQueued(),
            'nothing queued' => static fn () => $fake->assertNothingQueued(),
        ];
        foreach ($failures as $case => $assertion) {
            try {
                $assertion();
            } catch (AssertionFailedError) {
                continue;
            }
            self::fail("The {$case} assertion passed.");
        }
    }

    public function testTheFakeRefusesWhatTheQueueWouldRefuse(): void
    {
        $mailer = new Mailer($fake = new MailFake(), 'shop@example.test');

        $this->expectException(\LengthException::class);
        $this->expectExceptionMessageMatches('/over the 64 KiB job limit/');
        try {
            $mailer->to('ana@example.test')->queue((new Email())->subject('Big')->text('x')->attach(random_bytes(50_000), 'big.bin'));
        } finally {
            $fake->assertNothingQueued();
        }
    }

    public function testQueueWithoutADispatcherFailsInTheCaller(): void
    {
        $transport = new MemoryMailTransport();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Queued mail needs a Nimbus\Jobs\JobDispatcher: pass one to the Mailer.');
        try {
            (new Mailer($transport, 'shop@example.test'))->to('ana@example.test')->queue(MailMessage::make()->subject('x')->line('x'));
        } finally {
            self::assertSame([], $transport->sent);
        }
    }

    public function testTheDispatcherSurvivesWithTransportAndWithJobsAndFromEnvironment(): void
    {
        $first = new QueueFake();
        $second = new QueueFake();
        $message = static fn (): MailMessage => MailMessage::make()->subject('x')->line('x');
        $mailer = Mailer::fromEnvironment(['MAILER_DSN' => 'null://null', 'MAIL_FROM_ADDRESS' => 'shop@example.test'], $first);

        $mailer->withTransport(new MemoryMailTransport())->to('ana@example.test')->queue($message());
        $mailer->withJobs($second)->to('ana@example.test')->queue($message());

        $first->assertPushedTimes(SendQueuedMail::class, 1);
        $second->assertPushedTimes(SendQueuedMail::class, 1);
    }

    /** @return iterable<string, array{\Closure(): Email, class-string<\Throwable>, string}> */
    public static function unqueueableMessages(): iterable
    {
        yield 'no recipient' => [static fn (): Email => (new Email())->subject('x')->text('x'), \InvalidArgumentException::class, 'at least one recipient'];
        yield 'no body' => [static fn (): Email => (new Email())->to('ana@example.test')->subject('x'), \InvalidArgumentException::class, 'text or an HTML part'];
        yield 'custom body' => [
            static fn (): Email => (new Email())->to('ana@example.test')->setBody(new \Symfony\Component\Mime\Part\TextPart('x')),
            \InvalidArgumentException::class,
            'setBody()',
        ];
        yield 'subclass' => [
            static fn (): Email => (new class () extends Email {
            })->to('ana@example.test')->text('x'),
            \InvalidArgumentException::class,
            'Only a Symfony\Component\Mime\Email can be queued',
        ];
        yield 'part with extra header' => [
            static function (): Email {
                $part = new \Symfony\Component\Mime\Part\DataPart('x', 'a.txt', 'text/plain');
                $part->getHeaders()->addTextHeader('X-Part', 'y');
                return (new Email())->to('ana@example.test')->text('x')->addPart($part);
            },
            \InvalidArgumentException::class,
            'without extra headers',
        ];
    }

    /**
     * @param \Closure(): Email $email
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('unqueueableMessages')]
    public function testAMessageThatCannotBeQueuedFailsInTheCaller(\Closure $email, string $exception, string $message): void
    {
        $queue = new QueueFake();

        try {
            (new Mailer(new MemoryMailTransport(), 'shop@example.test', '', $queue))->queue($email());
            self::fail('The message was queued.');
        } catch (\Throwable $refused) {
            self::assertInstanceOf($exception, $refused);
            self::assertStringContainsString($message, $refused->getMessage());
        }
        $queue->assertNothingPushed();
    }

    /** @return iterable<string, array{\Closure(array<string, mixed>): array<mixed>}> */
    public static function tamperedPayloads(): iterable
    {
        yield 'extra key' => [static fn (array $payload): array => $payload + ['class' => 'Evil']];
        yield 'unknown header type' => [static function (array $payload): array {
            $payload['message']['headers'][0]['type'] = 'object';
            return $payload;
        }];
        yield 'header name with a colon' => [static function (array $payload): array {
            $payload['message']['headers'][0]['name'] = 'X-A: b';
            return $payload;
        }];
        yield 'invalid base64' => [static function (array $payload): array {
            $payload['message']['attachments'][0]['base64'] = '***';
            return $payload;
        }];
        yield 'unknown disposition' => [static function (array $payload): array {
            $payload['message']['attachments'][0]['disposition'] = 'form-data';
            return $payload;
        }];
        yield 'invalid address' => [static function (array $payload): array {
            foreach ($payload['message']['headers'] as $index => $header) {
                if ($header['type'] === 'mailboxes') {
                    $payload['message']['headers'][$index]['addresses'][0][0] = 'not an address';
                }
            }
            return $payload;
        }];
        yield 'message is a string' => [static fn (array $payload): array => ['message' => 'x']];
    }

    /** @param \Closure(array<string, mixed>): array<mixed> $tamper */
    #[DataProvider('tamperedPayloads')]
    public function testATamperedJobPayloadIsRefused(\Closure $tamper): void
    {
        $payload = SendQueuedMail::of(self::richEmail()->to('ana@example.test')->from('shop@example.test'))->toJobPayload();

        /** @var array<string, mixed> $tampered */
        $tampered = $tamper($payload);
        $this->expectException(\UnexpectedValueException::class);
        SendQueuedMail::fromJobPayload($tampered);
    }

    /** @param \Closure(Mailer): void $queue */
    private function deliverThroughTheDatabaseQueue(TransportInterface $transport, \Closure $queue): void
    {
        $jobs = $this->databaseQueue();
        $mailer = new Mailer($transport, 'shop@example.test', 'Shop', $jobs);
        $queue($mailer);
        self::assertSame(JobRunResult::Completed, self::worker($jobs, $mailer)->runOne(self::NOW));
        self::assertSame(JobRunResult::Idle, self::worker($jobs, $mailer)->runOne(self::NOW));
    }

    private function databaseQueue(): DatabaseJobQueue
    {
        $this->database ??= QueueDatabase::create();
        return new DatabaseJobQueue($this->database->databases, self::codec(), clock: static fn (): int => self::NOW);
    }

    private static function codec(): JobCodec
    {
        return new JobCodec([SendQueuedMail::class]);
    }

    private static function worker(MemoryJobDispatcher|DatabaseJobQueue $queue, Mailer $mailer): JobWorker
    {
        $container = new Container();
        $container->instance(Mailer::class, $mailer);
        return new JobWorker($queue, new InvokableJobHandler($container), retryDelaySeconds: 5);
    }

    private static function richEmail(): Email
    {
        $email = (new Email())
            ->subject('Monthly report')
            ->text("Hello Ana,\nthe report is attached.")
            ->html('<p>Hello Ana,</p><p>the report is attached.</p><img src="cid:logo.png">')
            ->cc(new Address('copy@example.test', 'Copy'))
            ->bcc('audit@example.test')
            ->replyTo('help@example.test')
            ->priority(Email::PRIORITY_HIGH)
            ->attach(self::binary(), 'report.bin', 'application/octet-stream')
            ->addPart((new \Symfony\Component\Mime\Part\DataPart("\x89PNG\r\n\x1a\nlogo", 'logo.png', 'image/png'))
                ->asInline()
                ->setContentId('logo@shop.example.test'))
            ->addPart((new \Symfony\Component\Mime\Part\DataPart('stamp', 'stamp.gif', 'image/gif'))->asInline())
            ->addPart(new \Symfony\Component\Mime\Part\DataPart("total;\r\nÁgua=7\r\n", 'ledger.csv', 'text/csv', 'quoted-printable'));
        $email->sender(new Address('robot@shop.example.test', 'Shop robot'))->returnPath('bounces@shop.example.test');
        $email->getHeaders()
            ->addTextHeader('X-Ledger', 'ledger-7')
            ->addParameterizedHeader('X-Report', 'monthly', ['period' => '2026-11', 'format' => 'bin']);
        return self::withFixedIds($email);
    }

    private static function withFixedIds(Email $email): Email
    {
        $email->date(new \DateTimeImmutable('2026-12-27T18:00:00-03:00'));
        $email->getHeaders()->addIdHeader('Message-ID', 'report-7@shop.example.test');
        return $email;
    }

    private static function binary(): string
    {
        return implode('', array_map('chr', range(0, 255))) . "\r\n.\r\n";
    }

    /** The rendered message with the random MIME boundaries numbered in order. */
    private static function rendered(Email $email): string
    {
        $raw = $email->toString();
        preg_match_all('/boundary=([^\s;]+)/', $raw, $matches);
        foreach (array_values(array_unique($matches[1])) as $index => $boundary) {
            $raw = str_replace($boundary, "BOUNDARY{$index}", $raw);
        }
        return $raw;
    }

    /** @return list<string> */
    private static function recipients(Email $email): array
    {
        return array_values(array_map(static fn (Address $address): string => $address->getAddress(), Envelope::create($email)->getRecipients()));
    }
}
