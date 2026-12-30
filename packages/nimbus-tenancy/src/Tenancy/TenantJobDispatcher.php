<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

use Nimbus\Container\Container;
use Nimbus\Jobs\JobCodec;
use Nimbus\Jobs\JobDispatcher;
use Nimbus\Jobs\JobEnvelope;

/**
 * Dispatches jobs that remember their tenant: with a TenantContext in the container scope
 * (a request the ResolveTenantMiddleware resolved, an `ArcanoTenancy::run()`), the job is
 * wrapped in a {@see TenantJob} of that tenant; without one, it is dispatched as given. Run
 * the queue with a {@see TenantJobHandler}, which runs each job inside its tenant.
 *
 * Bind it as the application's JobDispatcher; the worker keeps reading the queue itself.
 * Pass the queue's JobCodec when the queue is persistent (database, Redis).
 */
final readonly class TenantJobDispatcher implements JobDispatcher
{
    public function __construct(
        private JobDispatcher $jobs,
        private Container $container,
        private ?JobCodec $codec = null,
    ) {
    }

    /** The envelope holds the TenantJob when the job was wrapped. */
    public function dispatch(object $job, int $maximumAttempts = 3, int $delaySeconds = 0): JobEnvelope
    {
        $context = $this->container->scopedValue(TenantContext::class);
        if ($context instanceof TenantContext && !$job instanceof TenantJob) {
            $job = TenantJob::wrap($context->tenant->identifier(), $job, $this->codec);
        }
        return $this->jobs->dispatch($job, $maximumAttempts, $delaySeconds);
    }
}
