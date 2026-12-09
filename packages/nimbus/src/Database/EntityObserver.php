<?php

declare(strict_types=1);

namespace Nimbus\Database;

/**
 * Sees the entities written through `ArcanoManager::entityManager()` after each successful
 * `run()`. Register one with `ArcanoManager::observe()`; pushinbr/nimbus-audit records its
 * audit trail through it. Observers run inside the caller's open transaction, if any, so
 * writes they make roll back with it; an exception they throw reaches the caller.
 */
interface EntityObserver
{
    public function observed(EntityChange $change): void;
}
