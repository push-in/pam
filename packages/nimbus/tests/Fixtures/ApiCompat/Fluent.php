<?php

declare(strict_types=1);

namespace Nimbus\Tests\Fixtures\ApiCompat;

trait Fluent
{
    public function fluent(?self $other = null): self
    {
        return $other ?? $this;
    }
}
