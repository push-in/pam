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

    public function testTheFirstScreenRenders(): void
    {
        // Mounting renders the screen the way the device does: an unknown
        // tag, a missing event handler or a p-model without its state fails
        // here with the line of the component file.
        $screen = Testing\mount(Hello::class);

        self::assertNotSame('', trim($screen->text()));
        $screen->unmount();
    }
}
