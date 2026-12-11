<?php

declare(strict_types=1);

namespace Nimbus\Tests\Testing;

use Nimbus\App;
use Nimbus\Testing\TestCase;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A package can install an error handler when the application boots (nimbus-view does, for
 * template warnings). TestCase boots before every test and pops what the boot pushed after it, so
 * PHPUnit 11, which restores the handler stack after each test, never reports the test as risky.
 */
#[CoversClass(TestCase::class)]
final class TestCaseErrorHandlersTest extends TestCase
{
    private ?BootErrorHandlerProvider $provider = null;

    protected function createApplication(): App
    {
        $this->provider = new BootErrorHandlerProvider();
        return (new App(discoverPackages: false))->provider($this->provider);
    }

    public function testTheHandlerPushedAtBootIsActiveDuringTheTest(): void
    {
        $provider = $this->provider();
        self::assertSame($provider->handler, self::top());
        trigger_error('during the test', E_USER_WARNING);
        self::assertSame(['during the test'], $provider->received);
    }

    public function testTearDownPopsEveryHandlerPushedSinceSetUp(): void
    {
        $provider = $this->provider();
        set_error_handler(static fn (): bool => true);

        $this->tearDown();
        self::assertSame($provider->previous, self::top(), 'The stack is back to what it was before setUp().');

        $this->setUp();
        self::assertSame($this->provider()->handler, self::top());
    }

    private function provider(): BootErrorHandlerProvider
    {
        return $this->provider ?? throw new \LogicException('The application is not created yet.');
    }

    private static function top(): mixed
    {
        $top = set_error_handler(null);
        restore_error_handler();
        return $top;
    }
}

final class BootErrorHandlerProvider implements ServiceProviderInterface
{
    public ?\Closure $handler = null;

    public mixed $previous = null;

    /** @var list<string> */
    public array $received = [];

    public function register(ApplicationInterface $application): void
    {
    }

    public function boot(ApplicationInterface $application): void
    {
        $this->handler = function (int $severity, string $message): bool {
            $this->received[] = $message;
            return true;
        };
        $this->previous = set_error_handler($this->handler);
    }
}
