<?php

declare(strict_types=1);

namespace Nimbus\Tests\QueueDashboard;

use Nimbus\Jobs\JobOutcome;
use Nimbus\QueueDashboard\QueueStats;
use Nimbus\QueueDashboard\RecordingJobHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueueStats::class)]
#[CoversClass(RecordingJobHandler::class)]
final class QueueStatsTest extends TestCase
{
    private const int T0 = 1_733_150_400; // a minute start

    private int $now = self::T0;

    public function testRunsAreSummedInMemoryAndWrittenEveryFiveSeconds(): void
    {
        $store = new SpyStore();
        $stats = $this->stats($store);
        $stats->record('default', false, 10.0);
        $this->now += 2;
        $stats->record('default', true, 30.0);
        self::assertSame([], $store->writes);

        $this->now += 3;
        $stats->record('default', false, 20.0);
        self::assertSame([
            'add nimbus:queue-stats:default:' . self::T0 . ':p',
            'increment nimbus:queue-stats:default:' . self::T0 . ':p 3',
            'add nimbus:queue-stats:default:' . self::T0 . ':f',
            'increment nimbus:queue-stats:default:' . self::T0 . ':f 1',
            'add nimbus:queue-stats:default:' . self::T0 . ':ms',
            'increment nimbus:queue-stats:default:' . self::T0 . ':ms 60',
        ], $store->writes);
        self::assertSame([QueueStats::TTL_SECONDS], array_values(array_unique($store->ttls)));
    }

    public function testANewMinuteWritesThePreviousOne(): void
    {
        $store = new SpyStore();
        $stats = $this->stats($store);
        $this->now = self::T0 + 58;
        $stats->record('default', false, 5.0);
        $this->now = self::T0 + 61; // 3 s later, within the flush interval, but a new minute
        $stats->record('default', false, 5.0);
        self::assertContains('increment nimbus:queue-stats:default:' . self::T0 . ':p 1', $store->writes);
        self::assertNotContains('add nimbus:queue-stats:default:' . (self::T0 + 60) . ':p', $store->writes);
    }

    public function testDestructFlushesAndSeriesCoversTheLastHour(): void
    {
        $store = new SpyStore();
        $stats = $this->stats($store);
        $stats->record('default', false, 4.0);
        $stats->record('default', true, 8.0);
        $stats->record('emails', false, 1.0);
        unset($stats);

        $reader = $this->stats($store);
        $store->reads = 0;
        $series = $reader->series('default', self::T0 + 30);
        self::assertCount(60, $series);
        self::assertSame(self::T0 - 59 * 60, $series[0]['t']);
        self::assertSame(['t' => self::T0, 'processed' => 2, 'failed' => 1, 'ms' => 12], $series[59]);
        self::assertSame(62, $store->reads, 'Empty minutes cost one read each.');
        self::assertSame(1, $reader->series('emails', self::T0)[59]['processed']);
    }

    public function testStoreFailuresNeverReachTheJob(): void
    {
        $store = new SpyStore();
        $store->failing = true;
        $stats = $this->stats($store);
        $handler = new RecordingJobHandler(static fn (object $job): JobOutcome => JobOutcome::Complete, $stats, 'default');
        $this->now += 10;
        self::assertSame(JobOutcome::Complete, $handler->handle(new \stdClass()));
        $stats->record('default', false, 1.0);
        $this->now += 10;
        $stats->record('default', false, 1.0);
        $store->failing = false;
        $stats->flush();
        self::assertSame([], $store->writes, 'The failed batches are dropped.');
    }

    public function testTheHandlerRecordsOutcomesAndRethrows(): void
    {
        $store = new SpyStore();
        $stats = $this->stats($store);
        $outcomes = [JobOutcome::Complete, JobOutcome::Retry, JobOutcome::DeadLetter];
        $handler = new RecordingJobHandler(static function (object $job) use (&$outcomes): JobOutcome {
            $next = array_shift($outcomes);
            return $next ?? throw new \RuntimeException('boom');
        }, $stats, 'default');

        self::assertSame(JobOutcome::Complete, $handler->handle(new \stdClass()));
        self::assertSame(JobOutcome::Retry, $handler->handle(new \stdClass()));
        self::assertSame(JobOutcome::DeadLetter, $handler->handle(new \stdClass()));
        try {
            $handler->handle(new \stdClass());
            self::fail('The exception must pass through.');
        } catch (\RuntimeException $error) {
            self::assertSame('boom', $error->getMessage());
        }
        $stats->flush();
        $minute = $stats->series('default', self::T0)[59];
        self::assertSame(4, $minute['processed']);
        self::assertSame(3, $minute['failed']);
    }

    private function stats(SpyStore $store): QueueStats
    {
        return new QueueStats($store, clock: fn (): int => $this->now);
    }
}
