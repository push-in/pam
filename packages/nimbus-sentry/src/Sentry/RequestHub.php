<?php

declare(strict_types=1);

namespace Nimbus\Sentry;

use Sentry\State\HubInterface;

/** @internal The hub of one request and how many `begin()` calls hold it. */
final class RequestHub
{
    public int $depth = 1;

    public function __construct(public readonly HubInterface $hub)
    {
    }
}
