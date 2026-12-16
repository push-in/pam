<?php

declare(strict_types=1);

namespace Nimbus\Tests\Console;

use Nimbus\App;
use Nimbus\Console\Commands\TinkerCommand;
use Nimbus\Console\Kernel;
use Nimbus\Console\Tinker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psy\ExecutionLoop\ProcessForker;
use Symfony\Component\Console\Output\BufferedOutput;

#[CoversClass(Tinker::class)]
#[CoversClass(TinkerCommand::class)]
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

    /** @return iterable<string, array{string, string}> */
    public static function executedCode(): iterable
    {
        // Board #827: the output of the code was lost, and a statement printed Psy\CodeCleaner\NoReturnValue.
        yield 'echo' => ['echo 6*7;', "42\n"];
        yield 'print_r and its value' => ['print_r([1, 2]);', "Array\n(\n    [0] => 1\n    [1] => 2\n)\ntrue\n"];
        yield 'output, then the value' => ['echo "hi"; 5', "hi\n5\n"];
        yield 'a scalar value' => ['6*7', "42\n"];
        yield 'a value from the scope' => ['$container->get("greeting")', "'hello from the app'\n"];
        yield 'an object value' => ['$app', "Nimbus\\App\n"];
        yield 'markup is not interpreted' => ['echo "<info>x</info>"; "<error>y</error>"', "<info>x</info>\n'<error>y</error>'\n"];
        yield 'null' => ['null', ''];
        yield 'a statement without a value' => ['$unused = null;', ''];
    }

    #[DataProvider('executedCode')]
    public function testExecutePrintsTheOutputOfTheCodeThenItsValue(string $code, string $expected): void
    {
        $output = new BufferedOutput();
        Tinker::execute(Tinker::application(null, $this->root), $code, $output);
        self::assertSame($expected, $output->fetch());
    }

    public function testExecuteLetsAThrowableOfTheCodeThrough(): void
    {
        $output = new BufferedOutput();
        try {
            Tinker::execute(Tinker::application(null, $this->root), 'echo "before"; throw new \DomainException("x");', $output);
            self::fail('The exception reaches the caller.');
        } catch (\DomainException $expected) {
            self::assertSame('x', $expected->getMessage());
        }
    }

    public function testTheTinkerCommandPrintsTheOutputOfTheCode(): void
    {
        $kernel = new Kernel(Tinker::application(null, $this->root), $this->root);

        self::assertSame(0, $kernel->call('tinker', ['--execute' => 'echo 6*7;']));
        self::assertSame("42\n", $kernel->output());
        self::assertSame(0, $kernel->call('tinker', ['--execute' => 'print_r(["a" => 1]); $container->get("greeting")']));
        self::assertSame("Array\n(\n    [a] => 1\n)\n'hello from the app'\n", $kernel->output());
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

    public function testTheCommandLinePrintsWhatTheCodePrints(): void
    {
        $output = [];
        exec(
            'cd ' . escapeshellarg($this->root) . ' && ' . escapeshellarg(PHP_BINARY) . ' '
                . escapeshellarg(dirname(__DIR__, 2) . '/bin/nimbus')
                . ' tinker --execute=' . escapeshellarg('echo strtoupper($container->get("greeting")), "\n"; print_r([7]);') . ' 2>&1',
            $output,
            $status,
        );
        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame(['HELLO FROM THE APP', 'Array', '(', '    [0] => 7', ')', 'true'], $output);
    }

    /**
     * Board #813: under PAM's embed SAPI (pcntl and posix, no cli_set_process_title())
     * PsySH's forked input loop died before the first prompt. disable_functions gives
     * the cli SAPI the same function table.
     */
    public function testTheInteractiveShellRunsWithoutCliSetProcessTitle(): void
    {
        [$status, $output] = $this->runTinkerOnATerminal(['-d', 'disable_functions=cli_set_process_title'], ['echo 40+2;', 'exit']);

        self::assertSame(0, $status, $output);
        self::assertStringNotContainsString('cli_set_process_title', $output);
        self::assertStringContainsString('42', str_replace('echo 40+2;', '', $output));
    }

    public function testTheShellForksOnlyWhereCliSetProcessTitleExists(): void
    {
        $app = Tinker::application(null, $this->root);
        // The cli SAPI keeps PsySH's default (fork when pcntl and posix exist); PAM's embed SAPI never forks.
        self::assertSame(
            ProcessForker::isSupported() && \function_exists('cli_set_process_title'),
            Tinker::configuration($app)->usePcntl(),
        );

        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'chdir(' . var_export($this->root, true) . ');'
            . 'var_export(Nimbus\Console\Tinker::configuration(Nimbus\Console\Tinker::application(null, getcwd()))->usePcntl());';
        [$status, $stdout, $stderr] = $this->runPhp(['-d', 'disable_functions=cli_set_process_title', '-r', $code]);
        self::assertSame(0, $status, $stdout . $stderr);
        self::assertSame('false', $stdout);
    }

    /**
     * Runs `bin/nimbus tinker` in the app root on a pseudo-terminal, as a user does, and
     * types each line after a prompt. Without the readline extension (PAM, many builds)
     * PsySH reads piped input without evaluating it, so a pipe would prove nothing. The
     * private HOME keeps PsySH away from the user's configuration and history.
     *
     * @param list<string> $phpOptions
     * @param list<string> $lines
     * @return array{int, string} The exit status and everything the shell wrote.
     */
    private function runTinkerOnATerminal(array $phpOptions, array $lines): array
    {
        $command = [PHP_BINARY, ...$phpOptions, dirname(__DIR__, 2) . '/bin/nimbus', 'tinker'];
        try {
            $process = proc_open($command, [0 => ['pty'], 1 => ['pty'], 2 => ['pty']], $pipes, $this->root, $this->environment());
        } catch (\ValueError $unsupported) {
            self::markTestSkipped('proc_open() has no pseudo-terminal support here: ' . $unsupported->getMessage());
        }
        self::assertIsResource($process);
        stream_set_blocking($pipes[1], false);
        $output = '';
        $prompts = 0;
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            $read = [$pipes[1]];
            $write = $except = null;
            if (stream_select($read, $write, $except, 0, 100_000) === 1) {
                // A pseudo-terminal reports a closed child as EIO.
                $chunk = @fread($pipes[1], 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $output .= $chunk;
            }
            // One line per prompt, so no line reaches the terminal before the shell reads it.
            if ($lines !== [] && substr_count($output, '> ') > $prompts) {
                $prompts = substr_count($output, '> ');
                fwrite($pipes[0], array_shift($lines) . "\n");
            }
            if (!proc_get_status($process)['running']) {
                break;
            }
        }
        $output .= (string) @stream_get_contents($pipes[1]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        return [proc_close($process), $output];
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runPhp(array $arguments): array
    {
        $process = proc_open([PHP_BINARY, ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $this->environment());
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    }

    /** @return array<string, string> */
    private function environment(): array
    {
        $home = $this->root . '/home';
        if (!is_dir($home)) {
            mkdir($home, 0700);
        }
        return [
            'HOME' => $home,
            'XDG_CONFIG_HOME' => $home . '/config',
            'XDG_DATA_HOME' => $home . '/data',
            'XDG_RUNTIME_DIR' => $home,
            'PATH' => (string) getenv('PATH'),
            'TERM' => 'dumb',
        ];
    }
}
