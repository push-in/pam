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
 * unwrapped, its tenant found again by the `identifier()` the dispatcher recorded and the
 * job given to `$handler` inside `ArcanoTenancy::run()` (or, with a Container instead of
 * the ArcanoManager, inside a container scope of the tenant). Any other job goes to
 * `$handler` as it is, outside a tenant.
 *
 * `$tenants` finds a tenant by its `identifier()`. A TenantRepository fits only when the
 * key the resolvers look up is that identifier; when they look up another key (a
 * subdomain, a header value), pass a callable that loads the tenant by its identifier.
 * The tenant found must report the recorded identifier: a tenant that no longer exists, or
 * one found under another key, fails the job with {@see TenantNotFoundException} before
 * anything runs. Pass the queue's JobCodec when the queue is persistent.
 */
final readonly class TenantJobHandler implements JobHandler
{
    /** @var \Closure(object): JobOutcome */
    private \Closure $handler;

    /** @var \Closure(string): ?Tenant */
    private \Closure $tenants;

    /**
     * @param JobHandler|callable(object): JobOutcome $handler
     * @param TenantRepository|callable(string): ?Tenant $tenants finds a tenant by its identifier()
     */
    public function __construct(
        JobHandler|callable $handler,
        TenantRepository|callable $tenants,
        private ArcanoManager|Container $scope,
        private ?JobCodec $codec = null,
    ) {
        $this->handler = $handler instanceof JobHandler
            ? $handler->handle(...)
            : \Closure::fromCallable($handler);
        $this->tenants = $tenants instanceof TenantRepository
            ? $tenants->findByIdentifier(...)
            : \Closure::fromCallable($tenants);
    }

    public function handle(object $job): JobOutcome
    {
        if (!$job instanceof TenantJob) {
            return ($this->handler)($job);
        }
        $tenant = ($this->tenants)($job->tenant)
            ?? throw new TenantNotFoundException('The tenant of a queued job no longer exists.');
        if ($tenant->identifier() !== $job->tenant) {
            throw new TenantNotFoundException(
                'The tenant found for a queued job has another identifier(); the TenantJobHandler must find tenants by identifier(), not by the key the resolvers read.',
            );
        }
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
