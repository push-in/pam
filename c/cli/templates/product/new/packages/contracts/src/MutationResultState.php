<?php

declare(strict_types=1);

namespace Product\Contracts;

enum MutationResultState: int
{
    case Accepted = 1;
}
