<?php

declare(strict_types=1);

namespace Nimbus\Tests\Maintenance;

use Nimbus\App;
use Nimbus\Console\Commands\DownCommand;
use Nimbus\Console\Commands\UpCommand;
use Nimbus\Console\Kernel;
use Nimbus\Maintenance\MaintenanceMiddleware;
use Nimbus\Maintenance\MaintenanceMode;
use Nimbus\Maintenance\MaintenanceState;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MaintenanceMode::class)]
#[CoversClass(MaintenanceState::class)]
#[CoversClass(MaintenanceMiddleware::class)]
#[CoversClass(DownCommand::class)]
#[CoversClass(UpCommand::class)]
final class MaintenanceModeTest extends TestCase
{
    private const string SECRET = 'let-the-team-in-1234';

    private string $root = '';

    private float $clock = 0.0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/nimbus-maintenance-' . bin2hex(random_bytes(6));
        mkdir($this->root);
        putenv('NIMBUS_MAINTENANCE_FILE');
    }

    protected function tearDown(): void
    {
        foreach ([$this->root . '/storage/framework', $this->root . '/storage'] as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                is_file($file) && unlink($file);
            }
            is_dir($directory) && rmdir($directory);
        }
        rmdir($this->root);
    }

    public function testDownAndUpCommandsShareTheStateFile(): void
    {
        if (!class_exists(\Symfony\Component\Console\Application::class)) {
            self::markTestSkipped('symfony/console is not installed.');
        }
        $kernel = new Kernel(null, $this->root);

        self::assertSame(0, $kernel->call('down', [
            '--secret' => self::SECRET,
            '--retry' => '60',
            '--allow' => ['/webhooks/*', '/status'],
            '--message' => 'Back at 10:00.',
        ]));
        self::assertStringContainsString('maintenance mode', $kernel->output());
        $file = $this->root . '/' . MaintenanceMode::DEFAULT_FILE;
        $contents = (string) file_get_contents($file);
        self::assertStringNotContainsString(self::SECRET, $contents, 'Only the hash of the secret is stored.');
        self::assertSame([], glob($file . '.*.tmp'), 'The temporary file was renamed into place.');

        $state = (new MaintenanceMode($file))->current();
        self::assertNotNull($state);
        self::assertSame([503, 60, ['/webhooks/*', '/status'], 'Back at 10:00.'], [$state->status, $state->retryAfter, $state->allow, $state->message]);
        self::assertTrue($state->acceptsSecret(self::SECRET));
        self::assertFalse($state->acceptsSecret('another-secret-of-16'));

        self::assertSame(0, $kernel->call('up'));
        self::assertStringContainsString('live', $kernel->output());
        self::assertFileDoesNotExist($file);
        self::assertSame(0, $kernel->call('up'));
        self::assertStringContainsString('was not in maintenance', $kernel->output());

        self::assertNotSame(0, $kernel->call('down', ['--secret' => 'short']));
        self::assertNotSame(0, $kernel->call('down', ['--status' => '200']));
        self::assertNotSame(0, $kernel->call('down', ['--retry' => 'soon']));
        self::assertFileDoesNotExist($file);
    }

    public function testWorkersSeeChangesWithinTheRecheckIntervalAndParseOnlyOnChange(): void
    {
        $file = $this->root . '/storage/framework/down';
        $writer = new MaintenanceMode($file);
        $worker = new MaintenanceMode($file, 1.0, fn (): float => $this->clock);

        self::assertFalse($worker->active());
        $writer->down(new MaintenanceState(1, retryAfter: 30));
        touch($file, time() - 5); // a file written this second is re-read on every check
        self::assertFalse($worker->active(), 'Cached until the interval passes.');
        $this->clock = 1.0;
        self::assertSame(30, $worker->current()?->retryAfter);

        $first = $worker->current();
        $this->clock = 2.0;
        self::assertSame($first, $worker->current(), 'An unchanged file is not parsed again.');

        $writer->up();
        $this->clock = 3.0;
        self::assertNull($worker->current());

        file_put_contents($file, 'not json');
        $this->clock = 4.0;
        $state = $worker->current();
        self::assertNotNull($state, 'An unreadable state file still means maintenance.');
        self::assertSame([503, null], [$state->status, $state->secretHash]);
    }

    public function testTheMiddlewareAnswersWithAProblemAndRetryAfter(): void
    {
        $app = $this->app(new MaintenanceState(1, retryAfter: 120, allow: ['/webhooks/*'], secretHash: MaintenanceState::hashSecret(self::SECRET)));

        $result = $this->get($app, '/orders');
        self::assertSame(503, $result['status']);
        self::assertSame(['120'], $result['headers']['retry-after'] ?? null);
        $body = json_decode($result['body'], true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(14, $body['code']);
        self::assertSame('Service Unavailable', $body['title']);

        foreach (['/health', '/ready', '/metrics/app', '/webhooks/pix'] as $path) {
            self::assertSame(200, $this->get($app, $path)['status'], $path);
        }
        self::assertSame(200, $this->get($app, '/orders', ['x-maintenance-bypass' => self::SECRET])['status']);
        self::assertSame(503, $this->get($app, '/orders', ['x-maintenance-bypass' => 'wrong-secret-0000000'])['status']);
    }

    public function testVisitingTheSecretPathSetsABypassCookie(): void
    {
        $app = $this->app(new MaintenanceState(1, secretHash: MaintenanceState::hashSecret(self::SECRET)));

        $visit = $this->get($app, '/' . self::SECRET, ['x-forwarded-proto' => 'https']);
        self::assertSame(302, $visit['status']);
        self::assertSame(['/'], $visit['headers']['location'] ?? null);
        $cookie = $visit['headers']['set-cookie'][0] ?? '';
        self::assertStringStartsWith(MaintenanceMiddleware::BYPASS_COOKIE . '=', $cookie);
        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('Secure', $cookie);
        self::assertStringContainsString('SameSite=Lax', $cookie);
        self::assertStringNotContainsString(self::SECRET, $cookie);

        $value = rawurldecode(explode(';', substr($cookie, strlen(MaintenanceMiddleware::BYPASS_COOKIE) + 1))[0]);
        self::assertSame(200, $this->get($app, '/orders', ['cookie' => MaintenanceMiddleware::BYPASS_COOKIE . '=' . $value])['status']);
        self::assertSame(503, $this->get($app, '/orders', ['cookie' => MaintenanceMiddleware::BYPASS_COOKIE . '=1.' . str_repeat('0', 64)])['status']);
        self::assertSame(503, $this->get($app, '/wrong-secret-0000000')['status']);

        $plain = $this->get($app, '/' . self::SECRET);
        self::assertStringNotContainsString('Secure', $plain['headers']['set-cookie'][0] ?? '');

        $state = new MaintenanceState(1, secretHash: MaintenanceState::hashSecret(self::SECRET));
        self::assertFalse($state->acceptsCookie($state->bypassCookie(100), 100), 'Expired cookies are refused.');
        $other = new MaintenanceState(1, secretHash: MaintenanceState::hashSecret('a-new-secret-for-down'));
        self::assertFalse($other->acceptsCookie($value, time()), 'A new secret invalidates old cookies.');
    }

    public function testRequestsPassWhileLiveAndCustomStatusesAndMessagesAreUsed(): void
    {
        $file = $this->root . '/storage/framework/down';
        $app = (new App(discoverPackages: false))
            ->middleware(new MaintenanceMiddleware(new MaintenanceMode($file, 0.0)));
        $app->get('/orders', static fn (Request $request, Response $response): Response => $response->json(['ok' => true]));

        self::assertSame(200, $this->get($app, '/orders')['status']);
        (new MaintenanceMode($file))->down(new MaintenanceState(1, status: 507, message: 'Disk upgrade.'));
        $result = $this->get($app, '/orders');
        self::assertSame(507, $result['status']);
        self::assertArrayNotHasKey('retry-after', $result['headers']);
        self::assertStringContainsString('Disk upgrade.', $result['body']);

        (new MaintenanceMode($file))->up();
        self::assertSame(200, $this->get($app, '/orders')['status'], 'The same worker serves again after up.');
    }

    public function testExactPathsIgnoreATrailingSlashLikeTheRouter(): void
    {
        $app = $this->app(new MaintenanceState(1, allow: ['/status/']));
        $app->get('/status', static fn (Request $request, Response $response): Response => $response->json(['ok' => true]));

        foreach (['/health/', '/ready', '/status', '/status/', '/metrics/'] as $path) {
            self::assertNotSame(503, $this->get($app, $path)['status'], $path);
        }
        foreach (['/orders/', '/healthz', '/statuses', '/metricsx'] as $path) {
            self::assertSame(503, $this->get($app, $path)['status'], $path);
        }
        $head = $app->handle(new Request('HEAD', '/orders', [], [], ''), new Response())->export();
        self::assertSame([503, ''], [$head['status'], $head['body']]);
    }

    public function testAWriteReplacesTheFileSoAReaderNeverSeesHalfAState(): void
    {
        $file = $this->root . '/storage/framework/down';
        $mode = new MaintenanceMode($file, 0.0);
        $mode->down(new MaintenanceState(1, message: str_repeat('a', 255)));
        $before = fopen($file, 'rb');
        self::assertIsResource($before);
        $inode = fstat($before)['ino'] ?? null;

        $mode->down(new MaintenanceState(2, message: str_repeat('b', 255), allow: array_map(static fn (int $i): string => '/path-' . $i, range(1, 64))));

        // A reader that opened the old file still reads all of it; the path now names a new file.
        $old = json_decode((string) stream_get_contents($before), true, 4, JSON_THROW_ON_ERROR);
        fclose($before);
        self::assertIsArray($old);
        self::assertSame(1, $old['since']);
        clearstatcache(true, $file);
        self::assertNotSame($inode, stat($file)['ino'] ?? null);
        $state = $mode->current();
        self::assertNotNull($state);
        self::assertSame(2, $state->since);
        self::assertCount(64, $state->allow);
        self::assertSame([], glob($file . '.*.tmp'));
    }

    public function testAFailedWriteKeepsThePreviousState(): void
    {
        $directory = $this->root . '/storage/framework';
        $mode = new MaintenanceMode($directory . '/down', 0.0);
        $mode->down(new MaintenanceState(1, retryAfter: 60));
        chmod($directory, 0555);
        try {
            if (is_writable($directory)) {
                self::markTestSkipped('The directory stays writable (running as root).');
            }
            try {
                $mode->down(new MaintenanceState(2, retryAfter: 90));
                self::fail('The write into a read-only directory succeeded.');
            } catch (\RuntimeException) {
                self::addToAssertionCount(1);
            }
        } finally {
            chmod($directory, 0775);
        }
        self::assertSame([1, 60], [$mode->current()?->since, $mode->current()?->retryAfter]);
        self::assertSame([], glob($directory . '/down.*.tmp'));
    }

    public function testARewriteInTheSameSecondThatReusesTheInodeIsNotMistakenForTheCachedState(): void
    {
        $file = $this->root . '/storage/framework/down';
        $writer = new MaintenanceMode($file, 0.0);
        $worker = new MaintenanceMode($file, 0.0);
        $since = time();
        $old = MaintenanceState::hashSecret('old-secret-aaaaaaaa');
        $new = MaintenanceState::hashSecret('new-secret-bbbbbbbb');

        // down, a worker reads it, then up and down again: on ext4 the new file usually
        // gets the freed inode back, with the same size and the same mtime second.
        $writer->down(new MaintenanceState($since, secretHash: $old));
        self::assertSame($old, $worker->current()?->secretHash);
        $writer->up();
        $writer->down(new MaintenanceState($since, secretHash: $new));

        self::assertSame($new, $worker->current()?->secretHash, 'the worker kept the rotated-out secret');
    }

    public function testInvalidStatesAreRejected(): void
    {
        foreach ([
            static fn (): MaintenanceState => new MaintenanceState(1, status: 302),
            static fn (): MaintenanceState => new MaintenanceState(1, retryAfter: 0),
            static fn (): MaintenanceState => new MaintenanceState(1, allow: ['no-slash']),
            static fn (): MaintenanceState => new MaintenanceState(1, message: "two\nlines"),
            static fn (): MaintenanceState => new MaintenanceState(1, secretHash: 'plain'),
        ] as $index => $build) {
            try {
                $build();
                self::fail("State {$index} was accepted.");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private function app(MaintenanceState $state): App
    {
        $file = $this->root . '/storage/framework/down';
        (new MaintenanceMode($file))->down($state);
        $app = (new App(discoverPackages: false))
            ->middleware(new MaintenanceMiddleware(new MaintenanceMode($file)));
        $ok = static fn (Request $request, Response $response): Response => $response->json(['ok' => true]);
        foreach (['/orders', '/health', '/ready', '/metrics/app', '/webhooks/pix'] as $path) {
            $app->get($path, $ok);
        }
        return $app;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    private function get(App $app, string $path, array $headers = []): array
    {
        $result = $app->handle(new Request('GET', $path, [], array_map(static fn (string $value): array => [$value], $headers), ''), new Response())->export();
        /** @var array{status: int, headers: array<string, list<string>>, body: string} $result */
        return $result;
    }
}
