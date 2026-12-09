<?php

declare(strict_types=1);

namespace Pam\Http\Psr7\Tests;

use Http\Psr7Test\RequestIntegrationTest;
use Pam\Http\Psr7\Factory;

final class RequestTest extends RequestIntegrationTest
{
    public function createSubject()
    {
        return (new Factory())->createRequest('GET', '/');
    }
}
