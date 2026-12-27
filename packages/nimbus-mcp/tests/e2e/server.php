<?php

declare(strict_types=1);

// End-to-end fixture: the test app served by the PAM runtime (`pam start tests/e2e/server.php`).
// tests/e2e/run.sh starts it and drives it with the SDK's own client over real HTTP. Every cache
// operation (MCP sessions, discovery) waits on PAM's async runtime, as a Redis store does.

use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Cache\Repository;
use Nimbus\Mcp\McpServer;
use Nimbus\Tests\Mcp\Fixtures\Tools\PriceList;
use Nimbus\Tests\Mcp\Support\SuspendingStore;
use Nimbus\Tests\Mcp\Support\TokenAuthenticator;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = new App(false);
$app->container()->instance(Authenticator::class, new TokenAuthenticator());
$app->container()->instance(Repository::class, new Repository(new SuspendingStore()));
$app->container()->singleton(PriceList::class, static fn (): PriceList => new PriceList());
$mcp = new McpServer('shop', '1.2.3', basePath: dirname(__DIR__) . '/Mcp/Fixtures', discover: ['Tools', 'Async']);
$mcp->mount($app, '/mcp');
$app->get('/builds', static fn (): array => ['builds' => $mcp->builds()]);
$app->listen((int) (getenv('PAM_PORT') ?: 39481), '127.0.0.1');
