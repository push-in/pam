<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

/**
 * The tenant of a queued job is gone (deleted between the dispatch and the run), or the
 * lookup returned a tenant with another identifier(): the job fails and is retried or
 * dead-lettered as any failure, and never runs without its tenant or in another one.
 */
final class TenantNotFoundException extends \RuntimeException
{
}
