<?php

declare(strict_types=1);

namespace Nimbus\Container;

/**
 * @internal What the container tells the developer when it cannot build the class, in place of
 * the generic "bind it, or register the service provider that binds it": usually the argument
 * of the service provider that binds the class.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Unresolved
{
    public function __construct(public string $hint)
    {
    }
}
