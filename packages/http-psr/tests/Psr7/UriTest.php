<?php

declare(strict_types=1);

namespace Pam\Http\Psr7\Tests;

use Http\Psr7Test\UriIntegrationTest;
use Pam\Http\Psr7\Factory;

final class UriTest extends UriIntegrationTest
{
    public function createUri($uri)
    {
        return (new Factory())->createUri($uri);
    }
}
