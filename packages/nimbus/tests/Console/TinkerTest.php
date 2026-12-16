<?php

declare(strict_types=1);

namespace Nimbus\Tests\Console;

use Nimbus\App;
use Nimbus\Console\Tinker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psy\ExecutionLoop\ProcessForker;

#[CoversClass(Tinker::class)]
final class TinkerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/nimbus-tinker-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/bootstrap', 0700, true);
        file_put_contents($this->root . '/bootstrap/app.php', <<<'PHP'
            <?php
            $app = new Nimbus\App(discoverPackages: false);
            $app->container()->instance('greeting', 'hello from the app');
            return $app;
            PHP);
        file_put_contents($this->root . '/factory.php', '<?php return static fn () => new Nimbus\App(discoverPackages: false);');
        file_put_contents($this->root . '/wrong.php', '<?php return 42;');
    }

    protected function tearDown(): void
    {
        // The shell tests give PsySH a HOME under the root, where it may write history.
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            \assert($entry instanceof \SplFileInfo);
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testItBootsTheApplicationAndExecutesCodeInItsScope(): void
    {
        $app = Tinker::application(null, $this->root);
        self::assertSame('hello from the app', $app->container()->get('greeting'));
        self::assertSame(['app', 'container'], array_keys(Tinker::scope($app)));

        $shell = Tinker::shell($app, false);
        self::assertSame('hello from the app', $shell->execute('$container->get("greeting")', true));
        self::assertSame($app, $shell->execute('$app', true));
    }

    public function testBootstrapFilesMayReturnAFactory(): void
    {
        self::assertInstanceOf(App::class, Tinker::application($this->root . '/factory.php', $this->root));
    }

    public function testInvalidBootstrapsAreReported(): void
    {
        try {
            Tinker::application($this->root . '/wrong.php', $this->root);
            self::fail('A bootstrap without an App should be rejected.');
        } catch (\RuntimeException $expected) {
            self::assertStringContainsString('must return a Nimbus\App', $expected->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        Tinker::application(null, sys_get_temp_dir() . '/nimbus-no-such-dir');
    }

    public function testTheCommandLineExecutesCode(): void
    {
        $output = [];
        // The command finds bootstrap/app.php in the directory it runs in.
        exec(
            'cd ' . escapeshellarg($this->root) . ' && ' . escapeshellarg(PHP_BINARY) . ' '
                . escapeshellarg(dirname(__DIR__, 2) . '/bin/nimbus')
                . ' tinker --execute=' . escapeshellarg('strtoupper($container->get("greeting"))') . ' 2>&1',
            $output,
            $status,
        );
        self::assertSame(0, $status, implode("\n", $output));
        self::assertContains("'HELLO FROM THE APP'", $output);
    }

    /**
     * Board #813: under PAM's embed SAPI (pcntl and posix, no cli_set_process_title())
     * PsySH's forked input loop died before the first prompt. disable_functions gives
     * the cli SAPI the same function table.
     */
    public function testTheInteractiveShellRunsWithoutCliSetProcessTitle(): void
    {
        [$status, $stdout, $stderr] = $this->runTinker(['-d', 'disable_functions=cli_set_process_title'], "echo 40+2;\n");

        self::assertSame(0, $status, $stdout . $stderr);
        self::assertStringNotContainsString('cli_set_process_title', $stdout . $stderr);
        self::assertMatchesRegularExpression('/^42$/m', $stdout);
    }

    public function testTheShellForksOnlyWhereCliSetProcessTitleExists(): void
    {
        $app = Tinker::application(null, $this->root);
        // Here (the cli SAPI) PsySH keeps its default: fork when pcntl and posix exist.
        self::assertSame(ProcessForker::isSupported(), Tinker::configuration($app)->usePcntl());

        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'chdir(' . var_export($this->root, true) . ');'
            . 'var_export(Nimbus\Console\Tinker::configuration(Nimbus\Console\Tinker::application(null, getcwd()))->usePcntl());';
        [$status, $stdout, $stderr] = $this->runPhp(['-d', 'disable_functions=cli_set_process_title', '-r', $code]);
        self::assertSame(0, $status, $stdout . $stderr);
        self::assertSame('false', $stdout);
    }

    /**
     * Runs `bin/nimbus tinker` in the app root with $input on a pipe (not a terminal) and
     * a private HOME, so PsySH reads and writes no user configuration or history.
     *
     * @param list<string> $phpOptions
     * @return array{int, string, string}
     */
    private function runTinker(array $phpOptions, string $input): array
    {
        return $this->runPhp([...$phpOptions, dirname(__DIR__, 2) . '/bin/nimbus', 'tinker'], $input);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runPhp(array $arguments, string $input = ''): array
    {
        $home = $this->root . '/home';
        if (!is_dir($home)) {
            mkdir($home, 0700);
        }
        $environment = ['HOME' => $home, 'XDG_CONFIG_HOME' => $home . '/config', 'XDG_DATA_HOME' => $home . '/data', 'XDG_RUNTIME_DIR' => $home, 'PATH' => (string) getenv('PATH')];
        $process = proc_open([PHP_BINARY, ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $environment);
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    }
}
