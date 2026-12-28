<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

use Nimbus\Jobs\JobCodec;
use Nimbus\Jobs\SerializableJob;

/**
 * A job dispatched inside a tenant: the tenant identifier and the job it carries.
 * {@see TenantJobDispatcher} wraps the jobs dispatched with a TenantContext, and
 * {@see TenantJobHandler} runs the carried job inside that tenant.
 *
 * In a persistent queue the carried job travels as its own JobCodec envelope, so it must
 * be registered in the codec next to this class, and its payload keeps two levels fewer
 * of the codec's depth limit. Nothing names a class: the carried job is decoded by the
 * codec of the worker.
 */
final readonly class TenantJob implements SerializableJob
{
    /**
     * @param array<mixed>|null $encoded The JobCodec envelope of the carried job, read back from a queue.
     */
    private function __construct(
        public string $tenant,
        private ?object $job,
        private ?array $encoded,
        private ?JobCodec $codec,
    ) {
    }

    /**
     * Wraps `$job` for `$tenant`. A persistent queue encodes it with `$codec`, which must
     * list both `$job`'s class and TenantJob; an in-memory queue keeps the object.
     */
    public static function wrap(string $tenant, object $job, ?JobCodec $codec = null): self
    {
        if ($tenant === '') {
            throw new \InvalidArgumentException('A tenant job needs the tenant identifier.');
        }
        if ($job instanceof self) {
            throw new \InvalidArgumentException('A tenant job cannot carry another tenant job.');
        }
        return new self($tenant, $job, null, $codec);
    }

    public static function jobName(): string
    {
        return 'nimbus.tenant-job';
    }

    public function toJobPayload(): array
    {
        if ($this->encoded !== null) {
            return ['tenant' => $this->tenant, 'job' => $this->encoded];
        }
        if (!$this->job instanceof SerializableJob || $this->codec === null) {
            throw new \LogicException(
                'A tenant job in a persistent queue needs a SerializableJob and the JobCodec given to TenantJobDispatcher.',
            );
        }
        $encoded = json_decode($this->codec->encode($this->job), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($encoded)) {
            throw new \UnexpectedValueException('The carried job did not encode to an envelope.');
        }
        return ['tenant' => $this->tenant, 'job' => $encoded];
    }

    public static function fromJobPayload(array $payload): self
    {
        $tenant = $payload['tenant'] ?? null;
        $job = $payload['job'] ?? null;
        if (array_keys($payload) !== ['tenant', 'job'] || !is_string($tenant) || $tenant === '' || !is_array($job)) {
            throw new \UnexpectedValueException('Encoded tenant job is invalid.');
        }
        return new self($tenant, null, $job, null);
    }

    /**
     * The carried job. A tenant job read back from a persistent queue decodes it with
     * `$codec`, the codec of that queue.
     */
    public function job(?JobCodec $codec = null): object
    {
        if ($this->job !== null) {
            return $this->job;
        }
        if ($this->encoded === null || $codec === null) {
            throw new \LogicException('A tenant job read from a queue needs the JobCodec of that queue to decode its job.');
        }
        return $codec->decode(json_encode($this->encoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
