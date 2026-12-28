<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

/**
 * The tenant of a queued job is gone (deleted between the dispatch and the run): the job
 * fails and is retried or dead-lettered as any failure, and never runs without its tenant.
 */
final class TenantNotFoundException extends \RuntimeException
{
}
