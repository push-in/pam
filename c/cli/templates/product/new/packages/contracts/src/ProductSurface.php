<?php

declare(strict_types=1);

namespace Product\Contracts;

enum ProductSurface: int
{
    case Server = 1;
    case Native = 2;
    case Desktop = 3;
}
