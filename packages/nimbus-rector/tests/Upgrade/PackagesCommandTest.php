<?php

declare(strict_types=1);

namespace Nimbus\Rector\Tests\Upgrade;

use Nimbus\Rector\Upgrade\ExtractedPackages;
use Nimbus\Rector\Upgrade\PackagesCommand;
use PHPUnit\Framework\TestCase;

final class PackagesCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/nimbus-packages-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/app/Providers', 0777, true);
        mkdir($this->directory . '/tests', 0777, true);
        file_put_contents($this->directory . '/app/Providers/AppServiceProvider.php', <<<'PHP'
            <?php

            namespace App\Providers;

            use Nimbus\Redis\{RedisPool, RedisCacheStore as Store};
            use Nimbus\Cache\Repository;
            use function view;

            final class AppServiceProvider
            {
                public function register($app): void
                {
                    // Nimbus\Admin\Admin in a comment does not count.
                    $cache = new Repository(new Store(RedisPool::fromEnvironment()));
                    \Nimbus\Telemetry\Telemetry::fromEnvironment()->install($app);
                    $app->openApi();
                    $queue = 'Nimbus\Jobs\RedisJobQueue';
                    echo view('home');
                }
            }
            PHP);
        file_put_contents($this->directory . '/tests/OrderTest.php', <<<'PHP'
            <?php

            final class OrderTest extends \Nimbus\Testing\TestCase
            {
                public function testIt(): void
                {
                    $this->fakeBroadcasts();
                    $other->docs();
                }
            }
            PHP);
        file_put_contents($this->directory . '/composer.json', json_encode([
            'name' => 'app/shop',
            'require' => ['pushinbr/nimbus' => '^0.8', 'php' => '^8.5', 'pushinbr/nimbus-otel' => '^0.8'],
            'autoload-dev' => new \stdClass(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testListsTheMissingPackages(): void
    {
        [$code, $output] = $this->runCommand([]);

        self::assertSame(1, $code);
        self::assertStringContainsString('pushinbr/nimbus-redis', $output);
        self::assertMatchesRegularExpression('#pushinbr/nimbus-otel\s+ok\s+Nimbus\\\\Telemetry\\\\Telemetry \(app/Providers/AppServiceProvider.php:15\)#', $output);
        self::assertStringContainsString('->fakeBroadcasts() (tests/OrderTest.php:7)', $output);
        self::assertStringNotContainsString('nimbus-admin', $output);
        self::assertStringContainsString(
            'Missing: pam composer require pushinbr/nimbus-broadcasting pushinbr/nimbus-openapi pushinbr/nimbus-redis pushinbr/nimbus-view',
            $output,
        );
    }

    public function testWriteAddsTheMissingPackagesInComposerOrder(): void
    {
        [$code, $output] = $this->runCommand(['--write']);

        self::assertSame(0, $code);
        self::assertStringContainsString('Added to composer.json', $output);
        $manifest = (string) file_get_contents($this->directory . '/composer.json');
        $decoded = json_decode($manifest, true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['require']);
        self::assertSame([
            'php',
            'pushinbr/nimbus',
            'pushinbr/nimbus-broadcasting',
            'pushinbr/nimbus-openapi',
            'pushinbr/nimbus-otel',
            'pushinbr/nimbus-redis',
            'pushinbr/nimbus-view',
        ], array_keys($decoded['require']));
        self::assertSame(ExtractedPackages::CONSTRAINT, $decoded['require']['pushinbr/nimbus-view']);
        self::assertStringContainsString('"autoload-dev": {}', $manifest);
        self::assertSame(0, $this->runCommand([])[0]);
    }

    public function testTheFullMetapackageCoversEverything(): void
    {
        file_put_contents($this->directory . '/composer.json', '{"require": {"pushinbr/nimbus-full": "^0.8"}}');

        [$code, $output] = $this->runCommand([]);

        self::assertSame(0, $code);
        self::assertStringContainsString('pushinbr/nimbus-full is required', $output);
    }

    public function testCodeWithoutExtractedPackages(): void
    {
        [$code, $output] = $this->runCommand(['app/Missing.php', '--composer=composer.json']);

        self::assertSame(0, $code);
        self::assertStringContainsString('does not use any package', $output);
    }

    public function testUnknownOptionsAreRejected(): void
    {
        self::assertSame(2, $this->runCommand(['--bogus'])[0]);
        self::assertStringContainsString('Usage:', $this->runCommand(['--help'])[1]);
    }

    public function testTheBinaryRuns(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/nimbus-packages');
        $output = [];
        exec('cd ' . escapeshellarg($this->directory) . ' && ' . $command . ' 2>&1', $output, $code);

        self::assertSame(1, $code);
        self::assertStringContainsString('Missing: pam composer require', implode("\n", $output));
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function runCommand(array $arguments): array
    {
        $output = '';
        $collect = static function (string $text) use (&$output): void {
            $output .= $text;
        };
        $code = (new PackagesCommand($collect, $collect))->run($arguments, $this->directory);
        return [$code, $output];
    }
}
