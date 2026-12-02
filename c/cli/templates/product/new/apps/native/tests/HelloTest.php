<?php

declare(strict_types=1);

use App\Hello;
use Pam\Native\App;
use Pam\Native\Plugin\PluginManager;
use Pam\Native\Testing;
use PHPUnit\Framework\TestCase;

final class HelloTest extends TestCase
{
    protected function setUp(): void
    {
        // What index.php and App::run() do: the app's components, then the
        // component libraries its plugins declare (PAM Native UI).
        App::components(dirname(__DIR__).'/src', dirname(__DIR__).'/.pam-native/components');
        PluginManager::boot(dirname(__DIR__));
    }

    protected function tearDown(): void
    {
        Testing\reset();
        PluginManager::reset();
    }

    public function testTheProductScreenRendersItsContract(): void
    {
        $screen = Testing\mount(Hello::class);
        $text = $screen->text();

        self::assertStringContainsString('All systems ready', $text);
        self::assertStringContainsString('Contract v1 · Native surface 2', $text);
        self::assertStringContainsString('Offline', $text);
        self::assertStringContainsString('Queue resilient check-in', $text);
        $screen->unmount();
    }
}
