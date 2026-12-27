<?php

declare(strict_types=1);

namespace Nimbus\Mcp\Support;

use Nimbus\Container\Container;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

/**
 * PSR-11 view of the Nimbus container, so the SDK builds tool, resource and prompt handlers
 * with the application's bindings and autowiring.
 *
 * @internal
 */
final readonly class ContainerAdapter implements ContainerInterface
{
    public function __construct(private Container $container)
    {
    }

    public function get(string $id): mixed
    {
        if (!$this->has($id)) {
            throw new class ("No entry or class found for {$id}.") extends \RuntimeException implements NotFoundExceptionInterface {
            };
        }
        try {
            return $this->container->get($id);
        } catch (Throwable $error) {
            throw new class ("Could not resolve {$id}: {$error->getMessage()}", 0, $error) extends \RuntimeException implements ContainerExceptionInterface {
            };
        }
    }

    public function has(string $id): bool
    {
        return $this->container->has($id) || class_exists($id);
    }
}
