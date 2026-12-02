<?php

declare(strict_types=1);

namespace Product\Contracts;

enum ProductMutationKind: int
{
    case CheckIn = 1;
}
