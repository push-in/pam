<?php

declare(strict_types=1);

namespace Nimbus\Tests\QueueDashboard;

use Nimbus\Auth\Gate;
use Nimbus\Container\Container;
use Nimbus\Metrics\MetricsRegistry;
use Nimbus\QueueDashboard\QueueDashboard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueueDashboard::class)]
final class QueueDashboardMetricsTest extends TestCase
{
    public function testGaugesAreSampledOncePerScrapeByQueue(): void
    {
        $default = new InMemoryQueue('default');
        $default->addJob('1', 'send-invoice', 100);
        $default->addJob('2', 'send-invoice', 5_000);
        $default->addJob('3', 'send-invoice', 100, leaseUntil: 200);
        $default->addFailed('f1', '{}', 50);
        $emails = new InMemoryQueue('emails');
        $emails->addJob('4', null, 100);

        $dashboard = (new QueueDashboard(new Gate(new Container()), clock: static fn (): int => 1_000))
            ->queue($default)
            ->queue($emails);
        $registry = new MetricsRegistry();
        $dashboard->metrics($registry);
        self::assertSame(0, $default->countCalls, 'Nothing is read before a scrape.');

        $output = $registry->render();
        self::assertStringContainsString("# TYPE nimbus_queue_pending gauge\nnimbus_queue_pending{queue=\"default\"} 1\nnimbus_queue_pending{queue=\"emails\"} 1\n", $output);
        self::assertStringContainsString('nimbus_queue_delayed{queue="default"} 1', $output);
        self::assertStringContainsString('nimbus_queue_running{queue="default"} 1', $output);
        self::assertStringContainsString('nimbus_queue_failed{queue="default"} 1', $output);
        self::assertStringContainsString('nimbus_queue_failed{queue="emails"} 0', $output);
        self::assertSame(1, $default->countCalls);

        $registry->render();
        self::assertSame(2, $default->countCalls, 'Each scrape reads the queues again.');
    }
}
