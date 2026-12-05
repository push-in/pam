<?php

declare(strict_types=1);

namespace Product\Contracts;

enum MutationDeliveryState: int
{
    case Delivered = 1;
    case Queued = 2;
}
