<?php

declare(strict_types=1);

namespace Tests;

use Nimbus\App;

abstract class TestCase extends \Nimbus\Testing\TestCase
{
    protected function createApplication(): App
    {
        $app = require dirname(__DIR__) . '/bootstrap/app.php';

        return $app;
    }
}
