<?php

declare(strict_types=1);

namespace Product\Contracts;

enum ReadinessState: int
{
    case Operational = 1;
    case Degraded = 2;
    case Offline = 3;
}
