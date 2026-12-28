<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp\Fixtures\Tools;

use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpTool;
use Nimbus\Auth\Principal;
use Nimbus\Container\Container;

/** Example application tools: resolved from the Nimbus container on every call. */
final class Catalog
{
    public function __construct(private readonly PriceList $prices, private readonly Container $container)
    {
    }

    /** The authenticated user of the current request. */
    #[McpTool(name: 'whoami')]
    public function whoami(): string
    {
        $user = $this->container->get(Principal::class);

        return $user instanceof Principal ? $user->identifier() : 'guest';
    }

    /** Price of one product, in cents. */
    #[McpTool(name: 'product_price')]
    public function price(string $sku): int
    {
        return $this->prices->of($sku);
    }

    /** How many times the tools of this worker were called (worker state, not session state). */
    #[McpTool(name: 'count_calls')]
    public function countCalls(): int
    {
        return ++$this->prices->calls;
    }

    #[McpResource(uri: 'catalog://currency', mimeType: 'application/json')]
    public function currency(): array
    {
        return ['currency' => 'BRL'];
    }
}
