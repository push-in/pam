<?php

declare(strict_types=1);

namespace Pam\Http\Psr7\Tests;

use Pam\Http\Psr7\Request;
use Pam\Http\Psr7\Response;
use Pam\Http\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/**
 * "123" is a valid header name (a token), but PHP stores a decimal string
 * key as an int, so a header array built from such names, including the one
 * getHeaders() returns, holds int keys (board #674).
 */
final class NumericHeaderNameTest extends TestCase
{
    public function testTheConstructorsAcceptHeaderArraysWithNumericNames(): void
    {
        $headers = ['123' => 'num', 'X-Other' => ['a', 'b']];
        self::assertIsInt(array_key_first($headers));

        foreach ([
            new ServerRequest('GET', '/', $headers),
            new Request('GET', '/', $headers),
            new Response(200, $headers),
        ] as $message) {
            self::assertSame(['num'], $message->getHeader('123'));
            self::assertSame('a, b', $message->getHeaderLine('x-other'));
        }
    }

    public function testGetHeadersFeedsAnotherMessageUnchanged(): void
    {
        $response = (new Response())->withHeader('123', 'num')->withAddedHeader('123', 'more');
        $copy = new Response(200, $response->getHeaders());

        self::assertSame(['num', 'more'], $copy->getHeader('123'));
        self::assertSame([123 => ['num', 'more']], $copy->getHeaders());
    }
}
