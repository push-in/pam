<?php

declare(strict_types=1);

namespace Pam\Http\Psr7\Tests;

use Http\Psr7Test\ServerRequestIntegrationTest;
use Pam\Http\Psr7\Factory;

final class ServerRequestTest extends ServerRequestIntegrationTest
{
    public function createSubject()
    {
        return (new Factory())->createServerRequest('GET', '/', $_SERVER);
    }
}
