<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mail;

use Nimbus\Container\Container;
use Nimbus\Jobs\DatabaseJobQueue;
use Nimbus\Jobs\InvokableJobHandler;
use Nimbus\Jobs\JobCodec;
use Nimbus\Jobs\JobRunResult;
use Nimbus\Jobs\JobWorker;
use Nimbus\Mail\MailFake;
use Nimbus\Mail\Mailer;
use Nimbus\Mail\SendQueuedMail;
use Nimbus\Tests\Jobs\QueueDatabase;
use Nimbus\Tests\Notifications\Fixtures\MemoryMailTransport;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

/** QA probes for #1387 (edge cases not in QueuedMailTest). */
final class QueuedMailQaTest extends TestCase
{
    private ?QueueDatabase $database = null;

    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    public function testALatin1TextBodyKeepsItsBytesThroughTheDatabaseQueue(): void
    {
        $latin1 = "\xC1gua e a\xE7\xFAcar"; // "Água e açúcar" in ISO-8859-1, not valid UTF-8
        $sent = $this->deliver((new Email())->to('ana@example.test')->subject('L1')->text($latin1, 'iso-8859-1'));
        self::assertSame($latin1, $sent->getTextBody());
        self::assertSame('iso-8859-1', $sent->getTextCharset());
    }

    public function testAnAttachmentFromPathIsQueuedWithItsBytes(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'qa1387');
        file_put_contents($file, random_bytes(4_000));
        $bytes = (string) file_get_contents($file);
        $email = (new Email())->to('ana@example.test')->subject('Path')->text('x')->attachFromPath($file, 'invoice.pdf', 'application/pdf');
        $queued = SendQueuedMail::of($email);
        unlink($file); // the worker runs later: the file may be gone
        $sent = $this->deliverJob($queued);
        self::assertSame($bytes, $sent->getAttachments()[0]->getBody());
        self::assertSame('invoice.pdf', $sent->getAttachments()[0]->getFilename());
    }

    public function testAnEmbeddedImageKeepsItsCidReference(): void
    {
        $sent = $this->deliver((new Email())->to('ana@example.test')->subject('Embed')
            ->html('<img src="cid:logo">')->embed("\x89PNG-bytes", 'logo', 'image/png'));
        self::assertStringNotContainsString('cid:logo"', $sent->toString(), 'cid:name is replaced by the content id');
        if (preg_match('/src=3D"cid:([^"]+)"/', $sent->toString(), $m) !== 1) {
            self::fail('The HTML part has no cid: reference.');
        }
        self::assertStringContainsString('Content-ID: <' . $m[1] . '>', $sent->toString());
    }

    public function testAssertNothingQueuedFailsWithASingleQueuedMail(): void
    {
        $fake = new MailFake();
        (new Mailer($fake, 'shop@example.test'))->to('ana@example.test')->queue((new Email())->subject('One')->text('x'));
        try {
            $fake->assertNothingQueued();
        } catch (AssertionFailedError) {
            $this->addToAssertionCount(1);
            return;
        }
        self::fail('assertNothingQueued() passed with one queued mail.');
    }

    public function testUnicodeHeavyMailNearTheLimitFailsInTheCallerNotInTheWorker(): void
    {
        $jobs = $this->queue();
        $mailer = new Mailer(new MemoryMailTransport(), 'shop@example.test', '', $jobs);
        $text = str_repeat('ação ', 9_000); // 45k chars, ~54 KB UTF-8; JSON escaping could grow it
        try {
            $mailer->to('ana@example.test')->queue((new Email())->subject('Big')->text($text));
        } catch (\LengthException) {
            self::assertSame(JobRunResult::Idle, $this->worker($jobs, $mailer)->runOne());
            return;
        }
        self::assertSame(JobRunResult::Completed, $this->worker($jobs, $mailer)->runOne());
    }

    private function deliver(Email $email): Email
    {
        return $this->deliverJob(SendQueuedMail::of($email));
    }

    private function deliverJob(SendQueuedMail $job): Email
    {
        $transport = new MemoryMailTransport();
        $jobs = $this->queue();
        $mailer = new Mailer($transport, 'shop@example.test', 'Shop', $jobs);
        $jobs->dispatch($job);
        self::assertSame(JobRunResult::Completed, $this->worker($jobs, $mailer)->runOne());
        self::assertCount(1, $transport->sent);
        return $transport->sent[0];
    }

    private function queue(): DatabaseJobQueue
    {
        $this->database ??= QueueDatabase::create();
        return new DatabaseJobQueue($this->database->databases, new JobCodec([SendQueuedMail::class]));
    }

    private function worker(DatabaseJobQueue $queue, Mailer $mailer): JobWorker
    {
        $container = new Container();
        $container->instance(Mailer::class, $mailer);
        return new JobWorker($queue, new InvokableJobHandler($container), retryDelaySeconds: 5);
    }
}
