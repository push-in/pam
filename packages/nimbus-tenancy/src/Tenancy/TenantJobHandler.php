<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

use Nimbus\Container\Container;
use Nimbus\Database\ArcanoManager;
use Nimbus\Jobs\JobCodec;
use Nimbus\Jobs\JobHandler;
use Nimbus\Jobs\JobOutcome;

/**
 * Runs the jobs of a {@see TenantJobDispatcher} inside their tenant: a {@see TenantJob} is
 * unwrapped, its tenant found again through the TenantRepository and the job given to
 * `$handler` inside `ArcanoTenancy::run()` (or, with a Container instead of the
 * ArcanoManager, inside a container scope of the tenant). Any other job goes to `$handler`
 * as it is, outside a tenant.
 *
 * A tenant that no longer exists fails the job with {@see TenantNotFoundException} before
 * anything runs. Pass the queue's JobCodec when the queue is persistent.
 */
final readonly class TenantJobHandler implements JobHandler
{
    /** @var \Closure(object): JobOutcome */
    private \Closure $handler;

    /**
     * @param JobHandler|callable(object): JobOutcome $handler
     */
    public function __construct(
        JobHandler|callable $handler,
        private TenantRepository $tenants,
        private ArcanoManager|Container $scope,
        private ?JobCodec $codec = null,
    ) {
        $this->handler = $handler instanceof JobHandler
            ? $handler->handle(...)
            : \Closure::fromCallable($handler);
    }

    public function handle(object $job): JobOutcome
    {
        if (!$job instanceof TenantJob) {
            return ($this->handler)($job);
        }
        $tenant = $this->tenants->findByIdentifier($job->tenant)
            ?? throw new TenantNotFoundException('The tenant of a queued job no longer exists.');
        $work = fn (): JobOutcome => ($this->handler)($job->job($this->codec));
        if ($this->scope instanceof ArcanoManager) {
            return ArcanoTenancy::run($this->scope, $tenant, $work);
        }
        $this->scope->beginScope([Tenant::class => $tenant, TenantContext::class => new TenantContext($tenant)]);
        try {
            return $work();
        } finally {
            $this->scope->endScope();
        }
    }
}
