<?php

declare(strict_types=1);

namespace Pam\Http\Psr7\Tests;

use Pam\Http\Psr7\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the conformance suite does not pin down and an attacker could use:
 * a path that reads as another host, user information that moves the host
 * for other parsers, and a Host header that carries the user information.
 */
final class SecurityTest extends TestCase
{
    public function testAPathWithLeadingSlashesNeverNamesAnotherHost(): void
    {
        $factory = new Factory();
        self::assertSame('/evil.example/steal', (string) $factory->createUri('')->withPath('//evil.example/steal'));
        $request = $factory->createServerRequest('GET', 'http://app.test//evil.example/x?next=1');
        self::assertSame('/evil.example/x?next=1', $request->getRequestTarget());
        self::assertSame('/evil.example/x', $request->getUri()->getPath());
        self::assertSame('app.test', $request->getUri()->getHost());
    }

    public function testUserInformationIsEncodedSoTheHostStaysTheSame(): void
    {
        $uri = (new Factory())->createUri('http://example.test/')->withUserInfo('foo@evil.example', 'pass#x');
        self::assertSame('http://foo%40evil.example:pass%23x@example.test/', (string) $uri);
        self::assertSame('example.test', parse_url((string) $uri, PHP_URL_HOST));
    }

    public function testTheHostHeaderNeverCarriesTheUserInformation(): void
    {
        $factory = new Factory();
        self::assertSame('app.test:8080', $factory->createRequest('GET', 'http://user:secret@app.test:8080/')->getHeaderLine('Host'));
        self::assertSame('app.test', $factory->createRequest('GET', 'http://user@app.test:80/')->getHeaderLine('Host'));
        $request = $factory->createRequest('GET', '/')->withUri($factory->createUri('https://user@app.test/'));
        self::assertSame('app.test', $request->getHeaderLine('Host'));
    }

    /** @return iterable<string, array{string}> */
    public static function hostsThatHideAnotherHost(): iterable
    {
        yield 'user information' => ['evil.example@app.test'];
        yield 'backslash, read as a slash by browsers' => ['app.test\\evil.example'];
        yield 'slash' => ['app.test/evil.example'];
        yield 'space' => ['app.test evil.example'];
    }

    #[DataProvider('hostsThatHideAnotherHost')]
    public function testAHostThatHidesAnotherHostIsRejected(string $host): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Factory())->createUri('http://app.test/')->withHost($host);
    }
}
