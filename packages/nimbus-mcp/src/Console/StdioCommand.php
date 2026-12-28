<?php

declare(strict_types=1);

namespace Nimbus\Mcp\Console;

use Nimbus\Console\Command;
use Nimbus\Mcp\McpServer;

/**
 * `pam bin/nimbus mcp:stdio`: the application's MCP server over stdin and stdout, for local
 * clients that start the server themselves. Uses the McpServer bound in the container.
 *
 * @internal
 */
final class StdioCommand extends Command
{
    protected $signature = 'mcp:stdio';

    protected $description = 'Serves the application MCP server over stdio (Claude Desktop, IDEs).';

    public function handle(): int
    {
        $container = $this->app()->container();
        if (!$container->has(McpServer::class) || !($server = $container->get(McpServer::class)) instanceof McpServer) {
            $this->error('Bind a Nimbus\\Mcp\\McpServer in the container first.');

            return self::FAILURE;
        }

        return $server->serveStdio($container);
    }
}
