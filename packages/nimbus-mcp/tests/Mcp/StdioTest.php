<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp;

use Nimbus\App;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Mcp\Console\StdioCommand;
use Nimbus\Mcp\McpServer;
use Nimbus\Tests\Mcp\Fixtures\Tools\PriceList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(McpServer::class)]
#[CoversClass(StdioCommand::class)]
final class StdioTest extends TestCase
{
    public function testTheSameRegistryAnswersOverStdio(): void
    {
        $app = new App(false);
        $app->container()->instance(Repository::class, new Repository(new MemoryStore()));
        $app->container()->singleton(PriceList::class, static fn (): PriceList => new PriceList());
        $server = new McpServer('shop', '1.2.3', basePath: __DIR__ . '/Fixtures', discover: ['Tools']);

        $lines = self::serve($server, $app, [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'stdio', 'version' => '1.0.0'],
            ]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'product_price', 'arguments' => ['sku' => 'sku-1']]],
        ]);

        $byId = [];
        foreach ($lines as $line) {
            $byId[$line['id'] ?? 'none'] = $line;
        }
        self::assertSame('shop', $byId[1]['result']['serverInfo']['name'] ?? null);
        $names = array_column($byId[2]['result']['tools'] ?? [], 'name');
        sort($names);
        self::assertSame(['count_calls', 'product_price', 'whoami'], $names);
        self::assertSame('1990', $byId[3]['result']['content'][0]['text'] ?? null);
    }

    public function testTheCommandNeedsABoundServer(): void
    {
        $app = new App(false);
        $tester = new CommandTester((new StdioCommand())->withApp($app));

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('Bind a Nimbus\Mcp\McpServer', $tester->getDisplay());
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    private static function serve(McpServer $server, App $app, array $messages): array
    {
        $input = fopen('php://memory', 'w+b');
        $file = tempnam(sys_get_temp_dir(), 'nimbus-mcp-stdio');
        self::assertIsString($file);
        $output = fopen($file, 'w+b');
        self::assertIsResource($input);
        self::assertIsResource($output);
        foreach ($messages as $message) {
            fwrite($input, json_encode($message, JSON_THROW_ON_ERROR) . "\n");
        }
        rewind($input);

        $server->serveStdio($app->container(), $input, $output);

        // The transport closes both streams when the input ends.
        $written = (string) file_get_contents($file);
        unlink($file);
        $lines = [];
        foreach (explode("\n", trim($written)) as $line) {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            $lines[] = $decoded;
        }

        return $lines;
    }
}
