<?php

declare(strict_types=1);

namespace Nimbus\Permission;

/** A role row: `team` is `''` for a global role. */
final readonly class Role
{
    public function __construct(public int $id, public string $name, public string $team = '')
    {
    }
}
