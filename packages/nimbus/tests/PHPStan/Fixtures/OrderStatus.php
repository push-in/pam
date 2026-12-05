<?php

declare(strict_types=1);

namespace Nimbus\Tests\PHPStan\Fixtures;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
}
