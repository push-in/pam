<?php

declare(strict_types=1);

namespace Nimbus\Tests\Testing;

use Nimbus\App;
use Nimbus\Container\Container;
use Nimbus\Events\EventDispatcher;
use Nimbus\Events\SyncEventDispatcher;
use Nimbus\Http\Client\Http;
use Nimbus\Http\Client\OutgoingRequest;
use Nimbus\Jobs\JobDispatcher;
use Nimbus\Jobs\JobEnvelope;
use Nimbus\Mail\MailFake;
use Nimbus\Mail\Mailer;
use Nimbus\Notifications\Mail\MailMessage;
use Nimbus\Storage\Disk;
use Nimbus\Storage\StorageManager;
use Nimbus\Testing\Event;
use Nimbus\Testing\Fakes;
use Nimbus\Testing\Mail;
use Nimbus\Testing\Queue;
use Nimbus\Testing\Storage;
use Nimbus\Testing\TestCase;
use Nimbus\Tests\Events\Fixtures\OrderShipped;
use Nimbus\Tests\Events\Fixtures\SendShipmentEmail;
use Pam\Http\Response;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Mime\Email;

#[CoversClass(Fakes::class)]
#[CoversClass(Queue::class)]
#[CoversClass(Event::class)]
#[CoversClass(Mail::class)]
#[CoversClass(Storage::class)]
#[CoversClass(MailFake::class)]
#[CoversClass(Mailer::class)]
#[CoversClass(TestCase::class)]
final class FakesTest extends TestCase
{
    protected function createApplication(): App
    {
        $app = new App(discoverPackages: false);
        $app->container()->singleton(
            EventDispatcher::class,
            static fn (Container $container): SyncEventDispatcher => (new SyncEventDispatcher($container))
                ->listen(OrderShipped::class, SendShipmentEmail::class),
        );
        $app->post('/orders/{id}', static function (string $id, Container $container, Response $response): Response {
            $jobs = $container->get(JobDispatcher::class);
            $events = $container->get(EventDispatcher::class);
            $mailer = $container->get(Mailer::class);
            $disk = $container->get(Disk::class);
            if (!$jobs instanceof JobDispatcher || !$events instanceof EventDispatcher || !$mailer instanceof Mailer || !$disk instanceof Disk) {
                throw new \LogicException('Fakes are not bound.');
            }
            $jobs->dispatch(new \ArrayObject(['order' => (int) $id]), delaySeconds: 60);
            $events->dispatch(new OrderShipped((int) $id));
            $mailer->to(['ana@example.test' => 'Ana'])->send(MailMessage::make()->subject("Order {$id}")->line('Shipped.'));
            $disk->put("invoices/{$id}.txt", "invoice {$id}");
            $remote = Http::post('https://erp.example.test/orders', ['id' => (int) $id]);
            return $response->json(['erp' => $remote->json('status')]);
        });
        $app->post('/orders/{id}/receipt', static function (string $id, Container $container, Response $response): Response {
            $mailer = $container->get(Mailer::class);
            if (!$mailer instanceof Mailer) {
                throw new \LogicException('Mailer is not bound.');
            }
            $mailer->to('ana@example.test')->queue(MailMessage::make()->subject("Receipt {$id}")->line('Paid.'));
            $mailer->to('ana@example.test')->later(600, MailMessage::make()->subject("Review {$id}")->line('How was it?'));
            return $response->json(['queued' => 2], 202);
        });
        return $app;
    }

    public function testQueuedMailIsRecordedByTheMailFake(): void
    {
        Mail::fake();
        Mail::assertNothingQueued();

        $this->postJson('/orders/12/receipt')->assertStatus(202);

        Mail::assertNothingSent();
        Mail::assertQueued(static fn (Email $email, int $delay): bool => $email->getSubject() === 'Receipt 12' && $delay === 0, 1);
        Mail::assertQueued(static fn (Email $email, int $delay): bool => $email->getSubject() === 'Review 12' && $delay === 600);
        Mail::assertQueued(null, 2);
        Mail::assertNotQueued(static fn (Email $email): bool => $email->getSubject() === 'Receipt 13');
        try {
            Mail::assertNothingQueued();
        } catch (AssertionFailedError) {
            return;
        }
        self::fail('assertNothingQueued() passed with two queued mails.');
    }

    public function testFacadesFakeTheApplicationServices(): void
    {
        Queue::fake();
        Event::fake();
        $mail = Mail::fake();
        $disk = Storage::fake();
        $http = $this->fakeHttp(['erp.example.test/*' => ['status' => 'synced']]);

        $this->postJson('/orders/12')->assertOk()->assertJson(['erp' => 'synced']);

        Queue::assertPushed(\ArrayObject::class, static fn (\ArrayObject $job, JobEnvelope $envelope): bool => $job['order'] === 12
            && $envelope->availableAt >= time() + 59);
        Queue::assertPushedTimes(\ArrayObject::class, 1);
        Queue::assertNotPushed(\stdClass::class);
        Event::assertDispatched(OrderShipped::class, static fn (OrderShipped $event): bool => $event->orderId === 12);
        Event::assertDispatchedTimes(OrderShipped::class, 1);
        Event::assertListening(OrderShipped::class, SendShipmentEmail::class);
        Mail::assertSentTo('ana@example.test', 'Order 12');
        Mail::assertSent(static fn (Email $email): bool => str_contains((string) $email->getTextBody(), 'Shipped.'), 1);
        Mail::assertSentCount(1);
        self::assertSame(['ana@example.test'], MailFake::addresses($mail->sent()[0]));
        $disk->assertExists('invoices/12.txt', 'invoice 12')->assertMissing('invoices/13.txt');
        Storage::disk()->assertExists('invoices/12.txt');
        $http->assertSent(static fn (OutgoingRequest $request): bool => $request->data() === ['id' => 12]);
    }

    public function testNothingAssertionsAndNamedDisks(): void
    {
        Queue::fake();
        Event::fake([OrderShipped::class]);
        Mail::fake();
        $avatars = $this->fakeStorage('avatars');
        $avatars->put('a.png', 'x');

        Queue::assertNothingPushed();
        Event::assertNothingDispatched();
        Mail::assertNothingSent();
        Mail::assertNotSent();
        $manager = $this->application()->container()->get(StorageManager::class);
        self::assertInstanceOf(StorageManager::class, $manager);
        $manager->disk('avatars')->assertExists('a.png');
    }

    public function testAssertionsNeedAFake(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Queue::fake()');
        Queue::assertNothingPushed();
    }
}
