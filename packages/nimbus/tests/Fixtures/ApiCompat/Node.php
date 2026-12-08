<?php

declare(strict_types=1);

namespace Nimbus\Tests\Fixtures\ApiCompat;

interface Node
{
    public function copy(): self;
}
