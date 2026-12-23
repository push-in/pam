<?php

declare(strict_types=1);

namespace Nimbus\Tests\QueueDashboard;

use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Gate;
use Nimbus\Auth\Principal;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\Cache\MemoryStore;
use Nimbus\QueueDashboard\QueueApi;
use Nimbus\QueueDashboard\QueueDashboard;
use Nimbus\QueueDashboard\QueueStats;
use Nimbus\Testing\TestCase;
use Pam\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(QueueDashboard::class)]
#[CoversClass(QueueApi::class)]
final class QueueDashboardHttpTest extends TestCase
{
    private const int NOW = 1_733_150_460;

    private InMemoryQueue $queue;
    private QueueStats $stats;

    public function testOverviewMatchesTheContract(): void
    {
        $this->stats->record('default', false, 12.0);
        $this->stats->record('default', true, 30.0);
        $this->stats->flush();

        $response = $this->user('admin')->getJson('/queues')->assertOk();
        $response->assertHeader('cache-control', 'no-store, private');
        $body = $response->json();
        self::assertIsArray($body);
        self::assertSame(['queues', 'generatedAt', 'canManage'], array_keys($body));
        self::assertSame(self::NOW, $body['generatedAt']);
        self::assertTrue($body['canManage']);
        $response->assertJsonPath('queues.0.name', 'default');
        $response->assertJsonPath('queues.0.driver', 'other');
        $response->assertJsonPath('queues.0.counts', ['pending' => 1, 'delayed' => 1, 'running' => 1, 'failed' => 3]);
        $response->assertJsonPath('queues.1.name', 'emails');
        $response->assertJsonPath('queues.1.throughput.avgMs', null);

        $throughput = $response->json('queues.0.throughput');
        self::assertIsArray($throughput);
        self::assertSame(['window', 'processed', 'failed', 'perMinute', 'avgMs', 'series'], array_keys($throughput));
        self::assertSame(3600, $throughput['window']);
        self::assertSame(2, $throughput['processed']);
        self::assertSame(1, $throughput['failed']);
        self::assertEqualsWithDelta(0.03, $throughput['perMinute'], 0.0001);
        self::assertEqualsWithDelta(21.0, $throughput['avgMs'], 0.0001);
        self::assertIsArray($throughput['series']);
        self::assertCount(60, $throughput['series']);
        self::assertSame(['t' => 1_733_146_920, 'processed' => 0, 'failed' => 0, 'avgMs' => null], $throughput['series'][0]);
        self::assertSame(1_733_150_460, $throughput['series'][59]['t']);
        self::assertSame(2, $throughput['series'][59]['processed']);
    }

    public function testJobListsNeverExposePayloads(): void
    {
        $this->user('viewer')->getJson('/queues/default/jobs')->assertOk()->assertExactJson(['data' => [[
            'id' => 'p1', 'name' => 'send-invoice', 'attempts' => 1, 'maxAttempts' => 3, 'availableAt' => 100,
            'leaseUntil' => null, 'failure' => 'RuntimeException', 'failedAt' => null,
        ]]]);
        $this->user('viewer')->getJson('/queues/default/jobs?state=running')->assertOk()->assertJsonPath('data.0.leaseUntil', self::NOW + 30);
        $this->user('viewer')->getJson('/queues/default/jobs?state=delayed')->assertOk()->assertJsonPath('data.0.id', 'd1');

        $failed = $this->user('viewer')->getJson('/queues/default/jobs?state=failed&limit=2')->assertOk();
        $failed->assertJsonCount(2, 'data');
        $failed->assertJsonPath('data.0', [
            'id' => 'f1', 'name' => 'send-report', 'attempts' => 3, 'maxAttempts' => null, 'availableAt' => null,
            'leaseUntil' => null, 'failure' => 'RuntimeException', 'failedAt' => 500,
        ]);
        $failed->assertJsonPath('data.1.name', null);
        self::assertStringNotContainsString('secret', $failed->body());
    }

    public function testInvalidParametersAndUnknownQueues(): void
    {
        $this->user('viewer')->getJson('/queues/default/jobs?state=done')->assertUnprocessableEntity()->assertJsonValidationErrors('state');
        $this->user('viewer')->getJson('/queues/default/jobs?limit=0')->assertUnprocessableEntity()->assertJsonValidationErrors('limit');
        $this->user('viewer')->getJson('/queues/default/jobs?limit=201')->assertUnprocessableEntity();
        $this->user('viewer')->getJson('/queues/default/jobs?limit=200')->assertOk();
        $missing = $this->user('viewer')->getJson('/queues/nope/jobs')->assertNotFound();
        self::assertStringStartsWith('application/problem+json', (string) $missing->header('content-type'));
        $this->user('admin')->postJson('/queues/nope/failed/f1/retry')->assertNotFound();
    }

    public function testRetryAndForgetOne(): void
    {
        $this->user('admin')->postJson('/queues/default/failed/f1/retry')->assertOk()->assertExactJson(['retried' => 1]);
        self::assertSame(['f1'], $this->queue->retried);
        $this->user('admin')->postJson('/queues/default/failed/f1/retry')->assertNotFound();
        $this->user('admin')->deleteJson('/queues/default/failed/f2')->assertOk()->assertExactJson(['forgotten' => 1]);
        $this->user('admin')->deleteJson('/queues/default/failed/f2')->assertNotFound();
        self::assertSame(['f3'], array_keys($this->queue->failedJobs));
    }

    public function testBulkRetryAndForget(): void
    {
        $this->user('admin')->postJson('/queues/default/failed/retry', ['ids' => ['f1', 'f1', 'missing', 'f3']])
            ->assertOk()->assertExactJson(['retried' => 2]);
        $this->user('admin')->postJson('/queues/default/failed/forget', ['all' => true])->assertOk()->assertExactJson(['forgotten' => 1]);
        self::assertSame([], $this->queue->failedJobs);

        $this->queue->addFailed('f9', '{}', 900);
        $this->user('admin')->postJson('/queues/default/failed/retry', ['all' => true])->assertOk()->assertExactJson(['retried' => 1]);
        $this->user('admin')->postJson('/queues/default/failed/retry', ['ids' => []])->assertUnprocessableEntity()->assertJsonValidationErrors('ids');
        $this->user('admin')->postJson('/queues/default/failed/forget', ['ids' => [1]])->assertUnprocessableEntity();
        $this->user('admin')->postJson('/queues/default/failed/forget', ['ids' => array_map(strval(...), range(1, 1_001))])->assertUnprocessableEntity();
        $this->user('admin')->postJson('/queues/default/failed/forget', ['all' => 'yes'])->assertUnprocessableEntity();
    }

    public function testBulkAllReadsFailedJobsInBatches(): void
    {
        foreach (range(1, 1_150) as $index) {
            $this->queue->addFailed("bulk-{$index}", str_repeat('x', 1_024), $index);
        }
        $this->queue->failedLimits = [];

        // 1,153 failed jobs: one call handles 1,000, reading at most 100 payloads at a time.
        $this->user('admin')->postJson('/queues/default/failed/retry', ['all' => true])->assertOk()->assertExactJson(['retried' => 1_000]);
        self::assertSame(array_fill(0, 10, QueueDashboard::BULK_BATCH), $this->queue->failedLimits);
        self::assertCount(153, $this->queue->failedJobs);

        // The rest in a second call, which stops at the first short batch.
        $this->queue->failedLimits = [];
        $this->user('admin')->postJson('/queues/default/failed/forget', ['all' => true])->assertOk()->assertExactJson(['forgotten' => 153]);
        self::assertSame([100, 100], $this->queue->failedLimits);
        self::assertSame([], $this->queue->failedJobs);
    }

    public function testBulkAllStopsWhenNothingMoves(): void
    {
        foreach (range(1, 250) as $index) {
            $this->queue->addFailed("stuck-{$index}", '{}', $index);
        }
        $this->queue->stuck = true;
        $this->queue->failedLimits = [];

        // Every job stays in place: the second batch brings no new id, and the call ends.
        $this->user('admin')->postJson('/queues/default/failed/retry', ['all' => true])->assertOk()->assertExactJson(['retried' => 0]);
        self::assertSame([100, 100], $this->queue->failedLimits);
        self::assertCount(253, $this->queue->failedJobs);
    }

    public function testBrowsersCannotChangeQueuesFromAnotherOrigin(): void
    {
        $this->user('admin')->postJson('/queues/default/failed/f1/retry', headers: ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden();
        $this->user('admin')->postJson('/queues/default/failed/retry', ['all' => true], ['Sec-Fetch-Site' => 'same-site'])->assertForbidden();
        $this->user('admin')->deleteJson('/queues/default/failed/f2', headers: ['Origin' => 'https://evil.example', 'Host' => 'ops.example'])->assertForbidden();
        $this->user('admin')->postJson('/queues/default/failed/forget', ['all' => true], ['Origin' => 'null', 'Host' => 'ops.example'])->assertForbidden();
        // The browser attaches stored Basic, Digest and Negotiate credentials to a cross-site form POST by itself.
        $this->user('admin')->postJson('/queues/default/failed/forget', ['all' => true], ['Sec-Fetch-Site' => 'cross-site', 'Authorization' => 'Basic YWRtaW46eA=='])->assertForbidden();
        $this->user('admin')->postJson('/queues/default/failed/retry', ['all' => true], ['Origin' => 'https://evil.example', 'Host' => 'ops.example', 'Authorization' => 'Digest username="admin"'])->assertForbidden();
        $this->user('admin')->postJson('/queues/default/failed/f1/retry', headers: ['Sec-Fetch-Site' => 'cross-site', 'Authorization' => 'Negotiate YIIB'])->assertForbidden();
        $this->user('admin')->postJson('/queues/default/failed/f1/retry', headers: ['Sec-Fetch-Site' => 'cross-site', 'Authorization' => 'NTLM TlRMTVNTUAAB'])->assertForbidden();
        // A bare scheme carries no token: it is not a Bearer request.
        $this->user('admin')->postJson('/queues/default/failed/f1/retry', headers: ['Sec-Fetch-Site' => 'cross-site', 'Authorization' => 'Bearer'])->assertForbidden();
        self::assertCount(3, $this->queue->failedJobs, 'Nothing changed.');
        // Reads stay open to a cross-origin browser request, as any GET.
        $this->user('viewer')->getJson('/queues', ['Sec-Fetch-Site' => 'cross-site'])->assertOk();

        // Same origin, a request without browser headers, and a request with a Bearer token pass.
        $this->user('admin')->postJson('/queues/default/failed/f1/retry', headers: ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://evil.example'])->assertOk();
        $this->user('admin')->deleteJson('/queues/default/failed/f2', headers: ['Origin' => 'https://ops.example:8443', 'Host' => 'OPS.example:8443'])->assertOk();
        $this->user('admin')->postJson('/queues/default/failed/forget', ['ids' => ['f3']], ['Sec-Fetch-Site' => 'cross-site', 'Authorization' => 'bearer test-token'])->assertOk();
        self::assertSame([], $this->queue->failedJobs);
    }

    public function testTheBearerSchemeIsMatchedWithoutRegardToCase(): void
    {
        // RFC 9110 auth schemes are case-insensitive; clients send `Bearer` as RFC 6750 writes it.
        $this->user('admin')->postJson('/queues/default/failed/f1/retry', headers: ['Sec-Fetch-Site' => 'cross-site', 'Authorization' => 'Bearer test-token'])->assertOk();
        $this->user('admin')->deleteJson('/queues/default/failed/f2', headers: ['Origin' => 'https://evil.example', 'Host' => 'ops.example', 'Authorization' => 'BEARER test-token'])->assertOk();
        self::assertSame(['f3'], array_keys($this->queue->failedJobs));
    }

    public function testViewersCannotManage(): void
    {
        $this->user('viewer')->getJson('/queues')->assertOk()->assertJsonPath('canManage', false);
        $this->user('viewer')->postJson('/queues/default/failed/f1/retry')->assertForbidden();
        $this->user('viewer')->postJson('/queues/default/failed/retry', ['all' => true])->assertForbidden();
        $this->user('viewer')->deleteJson('/queues/default/failed/f1')->assertForbidden();
        $this->user('viewer')->postJson('/queues/default/failed/forget', ['all' => true])->assertForbidden();
        self::assertCount(3, $this->queue->failedJobs);
    }

    public function testOutsidersAndGuestsAreRejected(): void
    {
        $this->user('outsider')->getJson('/queues')->assertForbidden();
        $this->user('outsider')->getJson('/queues/default/jobs')->assertForbidden();
        $this->application()->container()->instance(Authenticator::class, new class implements Authenticator {
            public function authenticate(Request $request): ?Principal
            {
                return null;
            }
        });
        $this->getJson('/queues')->assertUnauthorized();
    }

    public function testUndefinedAbilitiesDenyEveryone(): void
    {
        $this->user('admin')->getJson('/queues')->assertForbidden();
        $this->actingAs(new class implements Principal {
            public function identifier(): string
            {
                return 'root';
            }

            public function can(string $ability): bool
            {
                return true;
            }
        });
        $this->getJson('/queues')->assertForbidden();
        $this->postJson('/queues/default/failed/f1/retry')->assertForbidden();
    }

    protected function createApplication(): App
    {
        $app = new App(false);
        $gate = $app->container()->get(Gate::class);
        self::assertInstanceOf(Gate::class, $gate);
        if ($this->name() !== 'testUndefinedAbilitiesDenyEveryone') {
            $gate->define(QueueDashboard::VIEW, static fn (Principal $user): bool => in_array($user->identifier(), ['viewer', 'admin'], true));
            $gate->define(QueueDashboard::MANAGE, static fn (Principal $user): bool => $user->identifier() === 'admin');
        }

        $clock = static fn (): int => self::NOW;
        $this->stats = new QueueStats(new MemoryStore(), clock: $clock);
        $this->queue = new InMemoryQueue('default');
        $this->queue->addJob('p1', 'send-invoice', 100, attempts: 1, failure: 'RuntimeException');
        $this->queue->addJob('d1', 'send-invoice', self::NOW + 600);
        $this->queue->addJob('r1', null, 100, leaseUntil: self::NOW + 30, attempts: 1);
        $this->queue->addFailed('f1', '{"schema":1,"name":"send-report","payload":{"email":"secret@example.com"}}', 500);
        $this->queue->addFailed('f2', 'not json', 400, null);
        $this->queue->addFailed('f3', '{"schema":1,"name":"Bad Name","payload":{}}', 300);

        (new QueueDashboard($gate, $this->stats, $clock))
            ->queue($this->queue)
            ->queue(new InMemoryQueue('emails'))
            ->mount($app, '/queues');
        return $app;
    }

    private function user(string $user): static
    {
        return $this->actingAs(new TokenPrincipal($user, ['*'], 'test-token'));
    }
}
