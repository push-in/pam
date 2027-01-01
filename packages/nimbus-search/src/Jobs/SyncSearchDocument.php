<?php

declare(strict_types=1);

namespace Nimbus\Search\Jobs;

use Nimbus\Jobs\SerializableJob;
use Nimbus\Search\SearchManager;

/**
 * Queued after the commit of an entity write: reads the entity when the job runs and sends
 * its document to the index, or removes it when the row is gone. List it in the
 * application's `JobCodec`.
 */
final readonly class SyncSearchDocument implements SerializableJob
{
    /** @param class-string $entity */
    public function __construct(public string $entity, public int|string $id)
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $entity) !== 1) {
            throw new \InvalidArgumentException('The searchable entity class name is invalid.');
        }
    }

    public static function jobName(): string
    {
        return 'nimbus-search.sync';
    }

    public function toJobPayload(): array
    {
        return ['entity' => $this->entity, 'id' => $this->id];
    }

    public static function fromJobPayload(array $payload): self
    {
        $entity = $payload['entity'] ?? null;
        $id = $payload['id'] ?? null;
        if (!\is_string($entity) || !(\is_int($id) || (\is_string($id) && $id !== ''))) {
            throw new \UnexpectedValueException('Search sync job payload is invalid.');
        }
        /** @var class-string $entity */
        return new self($entity, $id);
    }

    public function handle(SearchManager $search): void
    {
        $index = $search->indexOf($this->entity);
        if ($index !== null) {
            $search->refresh($index, $this->id);
        }
    }
}
