<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp;

use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Container\Container;
use Nimbus\Mcp\Http\PsrBridge;
use Nimbus\Mcp\Support\CacheAdapter;
use Nimbus\Mcp\Support\ContainerAdapter;
use Nimbus\Mcp\Support\PamHttpFactories;
use Nimbus\Tests\Mcp\Fixtures\Tools\PriceList;
use Pam\Http\Psr7\Factory;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\SimpleCache\InvalidArgumentException;
use Http\Discovery\Psr17FactoryDiscovery;

#[CoversClass(CacheAdapter::class)]
#[CoversClass(ContainerAdapter::class)]
#[CoversClass(PsrBridge::class)]
#[CoversClass(PamHttpFactories::class)]
final class AdaptersTest extends TestCase
{
    public function testTheCacheKeepsItsOwnPrefixAndNeverFlushesTheApplicationCache(): void
    {
        $repository = new Repository(new MemoryStore());
        $repository->put('app-key', 'kept');
        $cache = new CacheAdapter($repository);

        self::assertTrue($cache->set('session-1', 'data', 60));
        self::assertSame('data', $repository->get('nimbus-mcp:session-1'));
        self::assertTrue($cache->has('session-1'));
        self::assertSame(['session-1' => 'data', 'missing' => 'none'], $cache->getMultiple(['session-1', 'missing'], 'none'));

        self::assertFalse($cache->clear());
        self::assertSame('kept', $repository->get('app-key'));
        self::assertSame('data', $cache->get('session-1'));

        $cache->set('session-1', null);
        self::assertFalse($cache->has('session-1'), 'null deletes: Nimbus stores read null as a miss');
        $cache->set('session-2', 'x', 0);
        self::assertFalse($cache->has('session-2'), 'a ttl of zero or less deletes');
        $cache->set('session-3', 'x', new \DateInterval('PT1H'));
        self::assertTrue($cache->has('session-3'));
        self::assertTrue($cache->setMultiple(['a' => 1, 'b' => 2]));
        self::assertTrue($cache->deleteMultiple(['a', 'b']));
        self::assertFalse($cache->has('a'));
    }

    /** @return iterable<string, array{string}> */
    public static function reservedKeys(): iterable
    {
        yield 'empty' => [''];
        foreach (str_split('{}()/\\@:') as $character) {
            yield $character => ['a' . $character . 'b'];
        }
    }

    #[DataProvider('reservedKeys')]
    public function testReservedCharactersAreInvalidKeys(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CacheAdapter(new Repository(new MemoryStore())))->get($key);
    }

    public function testTheContainerResolvesBindingsAndClassesAndReportsUnknownIds(): void
    {
        $container = new Container();
        $prices = new PriceList(['x' => 1]);
        $container->instance(PriceList::class, $prices);
        $adapter = new ContainerAdapter($container);

        self::assertSame($prices, $adapter->get(PriceList::class));
        self::assertTrue($adapter->has(\ArrayObject::class));
        self::assertInstanceOf(\ArrayObject::class, $adapter->get(\ArrayObject::class));
        self::assertFalse($adapter->has('not-a-binding'));
        $this->expectException(NotFoundExceptionInterface::class);
        $adapter->get('not-a-binding');
    }

    public function testTheBridgeCarriesMethodPathQueryHeadersAndBodyBothWays(): void
    {
        $bridge = new PsrBridge();
        $psr = $bridge->request(new Request('POST', '/mcp', ['a' => 'b'], [
            'host' => ['api.example.com'],
            'accept' => ['application/json', 'text/event-stream'],
            'mcp-session-id' => ['abc'],
        ], '{"jsonrpc":"2.0"}'));

        self::assertNotNull($psr);
        self::assertSame('POST', $psr->getMethod());
        self::assertSame('http://api.example.com/mcp?a=b', (string) $psr->getUri());
        self::assertSame(['a' => 'b'], $psr->getQueryParams());
        self::assertSame(['application/json', 'text/event-stream'], $psr->getHeader('accept'));
        self::assertSame('abc', $psr->getHeaderLine('mcp-session-id'));
        self::assertSame('{"jsonrpc":"2.0"}', (string) $psr->getBody());

        $factory = new Factory();
        $body = $factory->createStream('{"ok":true}');
        $body->read(3);
        $answer = $factory->createResponse(202)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Vary', ['Origin', 'Accept'])
            ->withBody($body);
        $exported = $bridge->respond($answer, new Response())->export();

        self::assertSame(202, $exported['status']);
        self::assertSame(['application/json'], $exported['headers']['content-type']);
        self::assertSame(['Origin', 'Accept'], $exported['headers']['vary']);
        self::assertSame('{"ok":true}', $exported['body'], 'the body is read from the start');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function malformedHosts(): iterable
    {
        yield 'userinfo' => [['api.example.com:1@evil.example']];
        yield 'path' => [['api.example.com/evil']];
        yield 'query' => [['api.example.com?x']];
        yield 'fragment' => [['api.example.com#x']];
        yield 'two hosts' => [['api.example.com', 'evil.example']];
        yield 'empty' => [['']];
    }

    /** @param list<string> $hosts */
    #[DataProvider('malformedHosts')]
    public function testAHostThatIsNotOneHostNameGivesNoRequest(array $hosts): void
    {
        self::assertNull((new PsrBridge())->request(new Request('POST', '/mcp', [], ['host' => $hosts], '')));
    }

    public function testTheUriTakesTheSchemeOfTheConnectionAndKeepsPortsAndAddresses(): void
    {
        $previous = $_SERVER['HTTPS'] ?? null;
        try {
            $_SERVER['HTTPS'] = 'on';
            $secure = (new PsrBridge())->request(new Request('GET', '/mcp', [], ['host' => ['api.example.com:8443']], ''));
            $_SERVER['HTTPS'] = 'off';
            $plain = (new PsrBridge())->request(new Request('GET', '/mcp', [], ['host' => ['[::1]:8080']], ''));
        } finally {
            if ($previous === null) {
                unset($_SERVER['HTTPS']);
            } else {
                $_SERVER['HTTPS'] = $previous;
            }
        }

        self::assertSame('https://api.example.com:8443/mcp', (string) $secure?->getUri());
        self::assertSame('http://[::1]:8080/mcp', (string) $plain?->getUri());
    }

    public function testDiscoveryFindsThePamFactories(): void
    {
        PamHttpFactories::register();
        PamHttpFactories::register();

        self::assertInstanceOf(Factory::class, Psr17FactoryDiscovery::findResponseFactory());
        self::assertSame([], PamHttpFactories::getCandidates(\Countable::class));
        self::assertSame(
            [['class' => Factory::class, 'condition' => Factory::class]],
            PamHttpFactories::getCandidates(ResponseFactoryInterface::class),
        );
    }
}
