<?php

declare(strict_types=1);

namespace Pam\Http\Psr7\Tests;

use Http\Psr7Test\StreamIntegrationTest;
use Pam\Http\Psr7\Factory;
use Psr\Http\Message\StreamInterface;

final class StreamTest extends StreamIntegrationTest
{
    public function createStream($data)
    {
        if ($data instanceof StreamInterface) {
            return $data;
        }
        $factory = new Factory();

        return is_resource($data) ? $factory->createStreamFromResource($data) : $factory->createStream((string) $data);
    }
}
