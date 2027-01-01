<?php

declare(strict_types=1);

namespace Nimbus\Search;

use Nimbus\Database\EntityChange;
use Nimbus\Database\EntityChangeType;
use Nimbus\Database\EntityObserver;

/**
 * Registered with `ArcanoManager::observe()` by `SearchServiceProvider`: a created or updated
 * #[Searchable] entity is indexed, a deleted one removed, once the write is committed.
 */
final readonly class SearchObserver implements EntityObserver
{
    public function __construct(private SearchManager $search)
    {
    }

    public function observed(EntityChange $change): void
    {
        $this->search->sync($change->entity, $change->type === EntityChangeType::Deleted);
    }
}
