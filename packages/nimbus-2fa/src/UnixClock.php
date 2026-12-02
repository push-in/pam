<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Psr\Clock\ClockInterface;

/** @internal The PSR-20 clock otphp needs, over the store's clock. */
final readonly class UnixClock implements ClockInterface
{
    public function __construct(private TwoFactorStore $store)
    {
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $this->store->now());
    }
}
