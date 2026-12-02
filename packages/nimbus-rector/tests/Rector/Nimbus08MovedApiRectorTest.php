<?php

declare(strict_types=1);

namespace Nimbus\Rector\Tests\Rector;

final class Nimbus08MovedApiRectorTest extends RuleTestCase
{
    protected static function fixtureDirectory(): string
    {
        return 'nimbus08';
    }

    public function provideConfigFilePath(): string
    {
        return __DIR__ . '/config/nimbus08.php';
    }
}
