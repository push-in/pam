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

    /** @return iterable<string, array{string}> */
    public static function headerNamesThatBreakTheLine(): iterable
    {
        yield 'final LF (a `$` without D matched before it)' => ["X-A\n"];
        yield 'CRLF and a second header' => ["X-A\r\nSet-Cookie: injected=1; x"];
        yield 'NUL' => ["X-A\0"];
        yield 'colon' => ['X-A: b'];
        yield 'space' => ['X A'];
        yield 'empty' => [''];
    }

    #[DataProvider('headerNamesThatBreakTheLine')]
    public function testAHeaderNameOutsideTheTokenGrammarIsRejected(string $name): void
    {
        $factory = new Factory();
        foreach ([
            static fn () => $factory->createResponse()->withHeader($name, 'v'),
            static fn () => $factory->createResponse()->withAddedHeader($name, 'v'),
            static fn () => new \Pam\Http\Psr7\Response(200, [$name => 'v']),
        ] as $build) {
            try {
                $build();
                self::fail('Header name accepted: ' . json_encode($name));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function headerValuesThatBreakTheLine(): iterable
    {
        yield 'CRLF and a second header' => ["/ok\r\nSet-Cookie: injected=1"];
        yield 'LF inside' => ["a\nb"];
        yield 'final LF (no longer trimmed away)' => ["a\n"];
        yield 'final CRLF' => ["a\r\n"];
        yield 'NUL inside' => ["/ok\0x"];
        yield 'final NUL (no longer trimmed away)' => ["a\0"];
    }

    #[DataProvider('headerValuesThatBreakTheLine')]
    public function testAHeaderValueWithCrLfOrNulIsRejected(string $value): void
    {
        $factory = new Factory();
        foreach ([
            static fn () => $factory->createResponse()->withHeader('Location', $value),
            static fn () => $factory->createResponse()->withHeader('Location', ['/fine', $value]),
            static fn () => $factory->createResponse()->withHeader('Location', '/fine')->withAddedHeader('location', $value),
            static fn () => new \Pam\Http\Psr7\Response(302, ['Location' => $value]),
        ] as $build) {
            try {
                $build();
                self::fail('Header value accepted: ' . json_encode($value));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOptionalWhitespaceAroundAValueIsStillTrimmed(): void
    {
        $response = (new Factory())->createResponse()->withHeader('X-Trace', " \tabc \t");
        self::assertSame(['abc'], $response->getHeader('x-trace'));
    }

    /** @return iterable<string, array{string}> */
    public static function reasonPhrasesThatBreakTheStatusLine(): iterable
    {
        yield 'CRLF and a header' => ["OK\r\nSet-Cookie: injected=1"];
        yield 'LF' => ["OK\n"];
        yield 'NUL' => ["OK\0"];
    }

    #[DataProvider('reasonPhrasesThatBreakTheStatusLine')]
    public function testAReasonPhraseWithCrLfOrNulIsRejectedEverywhere(string $phrase): void
    {
        $factory = new Factory();
        foreach ([
            static fn () => $factory->createResponse(200, $phrase),
            static fn () => $factory->createResponse()->withStatus(200, $phrase),
            static fn () => new \Pam\Http\Psr7\Response(200, [], '', $phrase),
        ] as $build) {
            try {
                $build();
                self::fail('Reason phrase accepted: ' . json_encode($phrase));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
