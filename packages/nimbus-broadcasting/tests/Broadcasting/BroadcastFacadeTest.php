<?php

declare(strict_types=1);

namespace Nimbus\Tests\Broadcasting;

use Nimbus\App;
use Nimbus\Broadcasting\BroadcastManager;
use Nimbus\Events\EventDispatcher;
use Nimbus\Events\SyncEventDispatcher;
use Nimbus\Testing\Broadcast;
use Nimbus\Testing\FakesBroadcasts;
use Nimbus\Testing\TestCase;
use Nimbus\Tests\Events\Fixtures\OrderStatusChanged;
use Nimbus\Tests\Events\Fixtures\PriceTicked;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Broadcast::class)]
final class BroadcastFacadeTest extends TestCase
{
    use FakesBroadcasts;

    protected function createApplication(): App
    {
        $app = new App(discoverPackages: false);
        $app->container()->singleton(EventDispatcher::class, SyncEventDispatcher::class);
        return $app;
    }

    public function testTheFakeRecordsBroadcasts(): void
    {
        Broadcast::fake();
        Broadcast::assertNothingBroadcast();

        $broadcasts = $this->application()->container()->get(BroadcastManager::class);
        self::assertInstanceOf(BroadcastManager::class, $broadcasts);
        $broadcasts->dispatch(new OrderStatusChanged(1, 'paid'));
        Broadcast::assertBroadcast('order.status', 'dashboard');
        Broadcast::assertNotBroadcast('order.status', 'other');
    }

    public function testDispatchedEventsReachTheFake(): void
    {
        $fake = $this->fakeBroadcasts();
        $events = $this->application()->container()->get(EventDispatcher::class);
        self::assertInstanceOf(EventDispatcher::class, $events);

        $events->dispatch(new PriceTicked(4.0));

        self::assertCount(1, $fake->broadcasts());
        Broadcast::assertBroadcast(PriceTicked::class, 'prices');
    }
}
