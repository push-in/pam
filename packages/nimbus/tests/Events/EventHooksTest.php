<?php

declare(strict_types=1);

namespace Nimbus\Tests\Events;

use Nimbus\Container\Container;
use Nimbus\Events\EventHook;
use Nimbus\Events\EventHooks;
use Nimbus\Events\SyncEventDispatcher;
use Nimbus\Tests\Events\Fixtures\OrderShipped;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EventHooks::class)]
#[CoversClass(SyncEventDispatcher::class)]
final class EventHooksTest extends TestCase
{
    public function testHooksRunAfterTheListenersInRegistrationOrder(): void
    {
        $container = new Container();
        /** @var \ArrayObject<int, string> $log */
        $log = new \ArrayObject();
        $events = (new SyncEventDispatcher($container))
            ->listen(OrderShipped::class, static function (object $event) use ($log): void {
                $log->append('listener');
            });

        $events->dispatch(new OrderShipped(1));
        self::assertSame(['listener'], $log->getArrayCopy());

        $hooks = EventHooks::of($container);
        self::assertSame($hooks, EventHooks::of($container));
        $hooks->add(new RecordingHook($log, 'first'))->add(new RecordingHook($log, 'ignored'))->add(new OtherHook($log));
        self::assertTrue($hooks->has(RecordingHook::class));
        self::assertCount(2, $hooks->all());

        $log->exchangeArray([]);
        $events->dispatch(new OrderShipped(2));

        self::assertSame(['listener', 'first:' . OrderShipped::class, 'other'], $log->getArrayCopy());
    }
}

final readonly class RecordingHook implements EventHook
{
    /** @param \ArrayObject<int, string> $log */
    public function __construct(private \ArrayObject $log, private string $name)
    {
    }

    public function dispatched(object $event, Container $container): void
    {
        $this->log->append($this->name . ':' . $event::class);
    }
}

final readonly class OtherHook implements EventHook
{
    /** @param \ArrayObject<int, string> $log */
    public function __construct(private \ArrayObject $log)
    {
    }

    public function dispatched(object $event, Container $container): void
    {
        $this->log->append('other');
    }
}
