<?php

declare(strict_types=1);

namespace Pam\Http\Psr7\Tests;

use Http\Psr7Test\ResponseIntegrationTest;
use Pam\Http\Psr7\Factory;

final class ResponseTest extends ResponseIntegrationTest
{
    public function createSubject()
    {
        return (new Factory())->createResponse();
    }
}
