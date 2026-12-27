<?php

declare(strict_types=1);

namespace Nimbus\Mcp\Support;

use Http\Discovery\ClassDiscovery;
use Http\Discovery\Strategy\DiscoveryStrategy;
use Pam\Http\Psr7\Factory;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

/**
 * Offers PAM's PSR-17 factory (pushinbr/pam-http-psr) to php-http/discovery.
 *
 * The SDK transport takes the factories it is given, but builds some of its middleware
 * (the handshake-era MCP-Protocol-Version check) without them, through discovery. A Nimbus
 * app has no nyholm or guzzle factory installed, so without this strategy that lookup fails
 * with a 500.
 *
 * @internal
 */
final class PamHttpFactories implements DiscoveryStrategy
{
    private const array TYPES = [
        RequestFactoryInterface::class,
        ResponseFactoryInterface::class,
        ServerRequestFactoryInterface::class,
        StreamFactoryInterface::class,
        UploadedFileFactoryInterface::class,
        UriFactoryInterface::class,
    ];

    private static bool $registered = false;

    /** Prepends the strategy once per process; later calls do nothing. */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        ClassDiscovery::prependStrategy(self::class);
        self::$registered = true;
    }

    /** @return list<array{class: class-string, condition: class-string}> */
    public static function getCandidates($type): array
    {
        return in_array($type, self::TYPES, true) ? [['class' => Factory::class, 'condition' => Factory::class]] : [];
    }
}
