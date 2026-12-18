<?php

declare(strict_types=1);

namespace Nimbus\Tests\Sentry;

use Nimbus\App;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Jobs\JobOutcome;
use Nimbus\Sentry\RequestScopedHub;
use Nimbus\Sentry\SentryJobHandler;
use Nimbus\Sentry\SentryReporter;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Scope;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

#[CoversClass(SentryReporter::class)]
#[CoversClass(RequestScopedHub::class)]
#[CoversClass(SentryJobHandler::class)]
final class SentryReporterTest extends TestCase
{
    private RecordingTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new RecordingTransport();
        $client = ClientBuilder::create(['dsn' => 'https://public@sentry.example/1', 'default_integrations' => false])
            ->setTransport($this->transport)
            ->getClient();
        SentrySdk::init()->bindClient($client);
        \Sentry\configureScope(static function (Scope $scope): void {
            $scope->setTag('service', 'orders');
        });
    }

    protected function tearDown(): void
    {
        SentrySdk::init();
    }

    public function testReportsServerErrorsWithRouteAndNotClientErrors(): void
    {
        $app = new App(discoverPackages: false);
        (new SentryReporter($app->container()))->install($app);
        $app->get('/orders/{id}', static function (): never {
            throw new \RuntimeException('database down');
        });
        $app->get('/missing', static function (): never {
            throw new HttpException(404, ProblemCode::NotFound, 'Not found.');
        });

        $app->handle(new Request('GET', '/missing', [], [], ''), new Response());
        $app->handle(new Request('GET', '/orders/7', ['token' => 'secret'], [], ''), new Response());

        self::assertCount(1, $this->transport->events);
        $event = $this->transport->events[0];
        self::assertSame('GET /orders/{id}', $event->getTransaction());
        self::assertSame('/orders/{id}', $event->getTags()['http.route']);
        self::assertSame('orders', $event->getTags()['service']);
        self::assertSame(\RuntimeException::class, $event->getExceptions()[0]->getType());
        self::assertStringNotContainsString('secret', (string) json_encode($event->getRequest()));
    }

    public function testRequestScopeDoesNotLeakIntoTheNextRequest(): void
    {
        $app = new App(discoverPackages: false);
        (new SentryReporter($app->container()))->install($app);
        $app->get('/tenant', static function (): never {
            \Sentry\configureScope(static function (Scope $scope): void {
                $scope->setTag('tenant', 'acme');
                $scope->setUser(['id' => '42']);
            });
            throw new \RuntimeException('first');
        });
        $app->get('/other', static function (): never {
            throw new \RuntimeException('second');
        });

        $app->handle(new Request('GET', '/tenant', [], [], ''), new Response());
        $app->handle(new Request('GET', '/other', [], [], ''), new Response());

        self::assertCount(2, $this->transport->events);
        [$first, $second] = $this->transport->events;
        self::assertSame('acme', $first->getTags()['tenant']);
        self::assertArrayNotHasKey('tenant', $second->getTags());
        self::assertNull($second->getUser());
        self::assertSame('orders', $second->getTags()['service'], 'the boot-time scope survives');
    }

    /**
     * Two requests in flight in one worker: the first suspends its Fiber (as on an
     * Http:: call) after putting its user in the scope, and the second fails in the
     * meantime (push-in/pam-team#432).
     */
    public function testConcurrentRequestsDoNotShareTheScope(): void
    {
        $app = new App(discoverPackages: false);
        (new SentryReporter($app->container()))->install($app);
        $app->get('/slow', static function (): never {
            \Sentry\configureScope(static function (Scope $scope): void {
                $scope->setUser(['id' => 'carol', 'email' => 'carol@example.test']);
                $scope->setTag('who', 'carol');
            });
            \Sentry\addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'auth', 'visited by carol'));
            \Fiber::suspend();
            throw new \RuntimeException('slow failed for carol');
        });
        $app->get('/boom', static function (): never {
            throw new \RuntimeException('boom raised by dave');
        });

        $carol = new \Fiber(static fn () => $app->handle(new Request('GET', '/slow', [], [], ''), new Response()));
        $carol->start();
        self::assertTrue($carol->isSuspended());
        $dave = new \Fiber(static fn () => $app->handle(new Request('GET', '/boom', [], [], ''), new Response()));
        $dave->start();
        self::assertTrue($dave->isTerminated());
        $carol->resume();
        self::assertTrue($carol->isTerminated());

        self::assertCount(2, $this->transport->events);
        [$daveEvent, $carolEvent] = $this->transport->events;
        self::assertSame('boom raised by dave', $daveEvent->getExceptions()[0]->getValue());
        self::assertNull($daveEvent->getUser(), 'carol must not appear in dave\'s error');
        self::assertArrayNotHasKey('who', $daveEvent->getTags());
        self::assertSame([], $daveEvent->getBreadcrumbs());
        self::assertSame('orders', $daveEvent->getTags()['service'], 'the worker scope reaches every request');

        self::assertSame('slow failed for carol', $carolEvent->getExceptions()[0]->getValue());
        self::assertSame('carol', $carolEvent->getUser()?->getId());
        self::assertSame('carol', $carolEvent->getTags()['who']);
        self::assertSame(['visited by carol'], array_map(
            static fn (Breadcrumb $crumb): ?string => $crumb->getMessage(),
            $carolEvent->getBreadcrumbs(),
        ));

        self::assertSame(0, self::hubs()->openRequests());
        \Sentry\configureScope(static function (Scope $scope): void {
            self::assertNull($scope->getUser(), 'nothing a request set reaches the worker scope');
        });
    }

    /** A Fiber the request starts with Pam\Async\async() writes to the request's scope. */
    public function testFibersARequestStartsShareItsScope(): void
    {
        if (!function_exists('Pam\\Async\\async')) {
            require_once dirname(__DIR__, 4) . '/runtime/async.php';
        }
        $app = new App(discoverPackages: false);
        (new SentryReporter($app->container()))->install($app);
        $app->get('/fanout', static function (): never {
            \Sentry\configureScope(static function (Scope $scope): void {
                $scope->setUser(['id' => 'erin']);
            });
            \Pam\Async\await(\Pam\Async\async(static function (): void {
                \Sentry\addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'http', 'upstream called'));
            }));
            throw new \RuntimeException('fanout failed');
        });
        $app->get('/boom', static function (): never {
            throw new \RuntimeException('boom');
        });

        (new \Fiber(static fn () => $app->handle(new Request('GET', '/fanout', [], [], ''), new Response())))->start();
        (new \Fiber(static fn () => $app->handle(new Request('GET', '/boom', [], [], ''), new Response())))->start();

        [$fanout, $boom] = $this->transport->events;
        self::assertSame('erin', $fanout->getUser()?->getId());
        self::assertSame(['upstream called'], array_map(
            static fn (Breadcrumb $crumb): ?string => $crumb->getMessage(),
            $fanout->getBreadcrumbs(),
        ));
        self::assertNull($boom->getUser());
        self::assertSame([], $boom->getBreadcrumbs(), 'the child Fiber wrote to its request, not to the worker');
        self::assertSame(0, self::hubs()->openRequests());
    }

    public function testTheHubsOfFinishedRequestsAreReleased(): void
    {
        $app = new App(discoverPackages: false);
        (new SentryReporter($app->container()))->install($app);
        $app->get('/user', static function (): string {
            \Sentry\configureScope(static function (Scope $scope): void {
                $scope->setUser(['id' => 'u']);
            });
            \Fiber::suspend();
            return 'ok';
        });

        $baseline = 0;
        for ($i = 0; $i < 10_000; ++$i) {
            // Two requests in flight at a time, finishing in the reverse order.
            $first = new \Fiber(static fn () => $app->handle(new Request('GET', '/user', [], [], ''), new Response()));
            $second = new \Fiber(static fn () => $app->handle(new Request('GET', '/user', [], [], ''), new Response()));
            $first->start();
            $second->start();
            self::assertSame(2, self::hubs()->openRequests());
            $second->resume();
            $first->resume();
            if ($i === 99) {
                gc_collect_cycles();
                $baseline = memory_get_usage();
            }
        }

        self::assertSame(0, self::hubs()->openRequests());
        self::assertSame([], $this->transport->events);
        gc_collect_cycles();
        self::assertLessThan(256 * 1024, memory_get_usage() - $baseline, 'memory stays flat over 9,900 requests');
    }

    /** Two reporters on one app share the request's hub; it closes after the last one. */
    public function testReportersShareTheRequestHub(): void
    {
        $app = new App(discoverPackages: false);
        (new SentryReporter($app->container()))->install($app);
        (new SentryReporter($app->container()))->install($app);
        $app->get('/tenant', static function (): never {
            \Sentry\configureScope(static function (Scope $scope): void {
                $scope->setTag('tenant', 'acme');
            });
            throw new \RuntimeException('first');
        });

        $app->handle(new Request('GET', '/tenant', [], [], ''), new Response());

        self::assertCount(2, $this->transport->events);
        foreach ($this->transport->events as $event) {
            self::assertSame('acme', $event->getTags()['tenant']);
        }
        self::assertSame(0, self::hubs()->openRequests());
    }

    private static function hubs(): RequestScopedHub
    {
        $hub = SentrySdk::getCurrentHub();
        self::assertInstanceOf(RequestScopedHub::class, $hub);
        return $hub;
    }

    /**
     * A request whose code writes the scope from a Fiber of its own (an event
     * loop callback, as Revolt/Amp libraries resume): that write must not reach
     * the requests the worker serves later. Each request runs in its own Fiber,
     * as in a PAM worker (push-in/pam-team#432, QA).
     */
    public function testScopeWrittenFromAFiberOfItsOwnDoesNotReachLaterRequests(): void
    {
        $app = new App(discoverPackages: false);
        (new SentryReporter($app->container()))->install($app);
        $app->get('/callback', static function (Response $response): Response {
            (new \Fiber(static function (): void {
                \Sentry\configureScope(static function (Scope $scope): void {
                    $scope->setUser(['id' => 'mallory']);
                    $scope->setTag('qa.who', 'mallory');
                });
            }))->start();
            return $response->json(['ok' => true]);
        });
        $app->get('/fail', static function (): never {
            throw new \RuntimeException('later');
        });
        $serve = static function (string $path) use ($app): void {
            (new \Fiber(static fn () => $app->handle(new Request('GET', $path, [], [], ''), new Response())))->start();
        };

        $serve('/callback');
        $serve('/fail');
        $serve('/fail');

        self::assertCount(2, $this->transport->events);
        foreach ($this->transport->events as $event) {
            self::assertNull($event->getUser(), 'a later request got the user a callback Fiber wrote');
            self::assertArrayNotHasKey('qa.who', $event->getTags());
            self::assertSame('orders', $event->getTags()['service'], 'the boot-time scope survives');
        }
        \Sentry\configureScope(static function (Scope $scope): void {
            self::assertNull($scope->getUser(), 'the worker scope is back to its boot state once idle');
        });
    }

    /**
     * Code that runs outside every request's Fiber while requests are in flight
     * (an event loop callback run by the scheduler, a timer between requests):
     * what it writes reaches neither a request in flight, nor a later request,
     * nor what the worker reports once idle.
     */
    public function testScopeWrittenOutsideRequestsWhileTheyAreInFlightIsDropped(): void
    {
        $app = new App(discoverPackages: false);
        (new SentryReporter($app->container()))->install($app);
        $app->get('/wait', static function (): never {
            \Fiber::suspend();
            throw new \RuntimeException('wait failed');
        });
        $app->get('/fail', static function (): never {
            throw new \RuntimeException('later');
        });
        $writeAsMallory = static function (): void {
            \Sentry\configureScope(static function (Scope $scope): void {
                $scope->setUser(['id' => 'mallory']);
                $scope->setTag('qa.who', 'mallory');
            });
        };

        $waiting = new \Fiber(static fn () => $app->handle(new Request('GET', '/wait', [], [], ''), new Response()));
        $waiting->start();
        $writeAsMallory();
        $waiting->resume();
        self::assertSame(0, self::hubs()->openRequests());
        (new \Fiber(static fn () => $app->handle(new Request('GET', '/fail', [], [], ''), new Response())))->start();
        \Sentry\captureMessage('reported by the idle worker');

        // Between requests too: a callback that runs while the worker is idle.
        $writeAsMallory();
        (new \Fiber(static fn () => $app->handle(new Request('GET', '/fail', [], [], ''), new Response())))->start();

        self::assertSame(
            ['wait failed', 'later', 'reported by the idle worker', 'later'],
            array_map(static fn ($event): ?string => ($event->getExceptions()[0] ?? null)?->getValue() ?? $event->getMessage(), $this->transport->events),
        );
        foreach ($this->transport->events as $event) {
            self::assertNull($event->getUser(), 'mallory reached an event');
            self::assertArrayNotHasKey('qa.who', $event->getTags());
            self::assertSame('orders', $event->getTags()['service'], 'the boot-time scope survives');
        }
    }

    public function testStackFrameArgumentsAreNotSent(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0'); // PAM's runtime default
        try {
            $app = new App(discoverPackages: false);
            (new SentryReporter($app->container()))->install($app);
            $app->get('/pay', static function (): never {
                SentryFrameArguments::charge('tok_live_SECRET', ['password' => 'hunter2']);
            });

            $app->handle(new Request('GET', '/pay', [], [], ''), new Response());
            (new SentryReporter())->capture(SentryFrameArguments::failure('Bearer sk_live_SECRET'));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        self::assertCount(2, $this->transport->events);
        foreach ($this->transport->events as $event) {
            $frames = $event->getExceptions()[0]->getStacktrace()?->getFrames() ?? [];
            self::assertNotSame([], $frames);
            foreach ($frames as $frame) {
                self::assertSame([], $frame->getVars(), (string) $frame->getFunctionName());
            }
            self::assertStringNotContainsString('SECRET', (string) json_encode(array_map(
                static fn ($frame): array => $frame->getVars(),
                $frames,
            )));
        }
    }

    public function testAnExplicitDataCollectionConfigurationDecidesAboutFrameVariables(): void
    {
        if (!class_exists(\Sentry\DataCollection\DataCollectionOptions::class)) {
            self::markTestSkipped('sentry/sentry < 4.40 has no data_collection option.');
        }
        $client = ClientBuilder::create([
            'dsn' => 'https://public@sentry.example/1',
            'default_integrations' => false,
            'data_collection' => ['stack_frame_variables' => true],
        ])->setTransport($this->transport)->getClient();
        SentrySdk::getCurrentHub()->bindClient($client);
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            (new SentryReporter())->capture(SentryFrameArguments::failure('kept-by-choice'));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        self::assertStringContainsString('kept-by-choice', (string) json_encode(array_map(
            static fn ($frame): array => $frame->getVars(),
            $this->transport->events[0]->getExceptions()[0]->getStacktrace()?->getFrames() ?? [],
        )));
    }

    public function testJobFailuresAreReportedAndRethrown(): void
    {
        $handler = new SentryJobHandler(
            static fn (object $job): JobOutcome => throw new \LogicException('bad payload'),
            new SentryReporter(),
        );
        try {
            $handler->handle(new \stdClass());
            self::fail('The job failure must reach the worker.');
        } catch (\LogicException) {
        }
        self::assertSame('stdClass', $this->transport->events[0]->getTags()['job']);
    }
}

final class RecordingTransport implements TransportInterface
{
    /** @var list<Event> */
    public array $events = [];

    public function send(Event $event): Result
    {
        $this->events[] = $event;
        return new Result(ResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }
}

final class SentryFrameArguments
{
    /** @param array<string, string> $credentials */
    public static function charge(string $token, array $credentials): never
    {
        throw new \RuntimeException('payment provider down');
    }

    public static function failure(string $reference): \RuntimeException
    {
        try {
            self::send($reference);
        } catch (\RuntimeException $error) {
            return $error;
        }
    }

    private static function send(string $reference): never
    {
        throw new \RuntimeException('upstream 502');
    }
}
