<?php

declare(strict_types=1);

namespace Pam\Http\Psr7\Tests;

use Http\Psr7Test\UploadedFileIntegrationTest;
use Pam\Http\Psr7\Factory;

final class UploadedFileTest extends UploadedFileIntegrationTest
{
    public function createSubject()
    {
        $factory = new Factory();

        return $factory->createUploadedFile($factory->createStream('writing to tempfile'));
    }
}
