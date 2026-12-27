<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp\Fixtures\Tools;

/** A container binding the tools depend on. */
final class PriceList
{
    public int $calls = 0;

    /** @param array<string, int> $prices */
    public function __construct(private readonly array $prices = ['sku-1' => 1990])
    {
    }

    public function of(string $sku): int
    {
        return $this->prices[$sku] ?? throw new \InvalidArgumentException("Unknown product {$sku}.");
    }
}
