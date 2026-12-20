<?php

declare(strict_types=1);

namespace Nimbus\Tests\Discovery;

use Nimbus\App;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Board #814: the `web` template turned package discovery off, so packages that declare
 * `extra.pam.providers` (nimbus-permission, -2fa, -audit, -broadcasting) were never
 * registered. With discovery on, an application that also registers one of them by hand
 * must still get one provider, configured the way it asked.
 */
#[CoversClass(App::class)]
final class DiscoveredProviderTest extends TestCase
{
    private string $root;

    private string $previous;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/nimbus-discovery-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/vendor/composer', 0700, true);
        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode(['packages' => [[
            'name' => 'acme/greeting',
            'extra' => ['pam' => ['providers' => [GreetingProvider::class]]],
        ]]], JSON_THROW_ON_ERROR));
        $this->previous = (string) getcwd();
        chdir($this->root);
        GreetingProvider::$log = [];
    }

    protected function tearDown(): void
    {
        chdir($this->previous);
        @unlink($this->root . '/.pam/cache/packages.json');
        @rmdir($this->root . '/.pam/cache');
        @rmdir($this->root . '/.pam');
        @unlink($this->root . '/vendor/composer/installed.json');
        @rmdir($this->root . '/vendor/composer');
        @rmdir($this->root . '/vendor');
        @rmdir($this->root);
    }

    public function testADiscoveredProviderRegistersAndBootsWithTheApplication(): void
    {
        $app = (new App())->boot();

        self::assertSame(['register default', 'boot default'], GreetingProvider::$log);
        self::assertSame('hello', $app->container()->get('greeting'));
        self::assertSame([GreetingCommand::class], $app->commandClasses());
    }

    public function testAnExplicitProviderOfADiscoveredClassReplacesIt(): void
    {
        $app = new App();
        $app->provider(new GreetingProvider('hi'));
        $app->boot();

        // The discovered one registered first (in the constructor), the explicit one after,
        // so its binding wins; only the explicit one boots.
        self::assertSame(['register default', 'register hi', 'boot hi'], GreetingProvider::$log);
        self::assertSame('hi', $app->container()->get('greeting'));
        self::assertSame([GreetingCommand::class], $app->commandClasses());
    }

    public function testAProviderRegisteredTwiceByTheApplicationStillBootsTwice(): void
    {
        // Only a discovered provider gives way; what the application registers is kept.
        $app = new App(discoverPackages: false);
        $app->provider(new GreetingProvider('a'));
        $app->provider(new GreetingProvider('b'));
        $app->boot();

        self::assertSame(['register a', 'register b', 'boot a', 'boot b'], GreetingProvider::$log);
    }
}

final class GreetingProvider implements ServiceProviderInterface
{
    /** @var list<string> */
    public static array $log = [];

    public function __construct(private readonly string $greeting = 'hello')
    {
    }

    public function register(ApplicationInterface $application): void
    {
        self::$log[] = 'register ' . ($this->greeting === 'hello' ? 'default' : $this->greeting);
        \assert($application instanceof App);
        $application->container()->instance('greeting', $this->greeting);
        $application->commands([GreetingCommand::class]);
    }

    public function boot(ApplicationInterface $application): void
    {
        self::$log[] = 'boot ' . ($this->greeting === 'hello' ? 'default' : $this->greeting);
    }
}

final class GreetingCommand extends \Symfony\Component\Console\Command\Command
{
}
