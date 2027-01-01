<?php

declare(strict_types=1);

namespace Nimbus\Search\Console;

use Nimbus\Console\Command;
use Nimbus\Search\SearchIndex;
use Nimbus\Search\SearchManager;

/** @internal */
abstract class SearchCommand extends Command
{
    /**
     * The application's SearchManager and the index of the `entity` argument, or null after
     * printing why there is none.
     *
     * @return array{SearchManager, SearchIndex}|null
     */
    protected function target(): ?array
    {
        $container = $this->app()->container();
        $search = $container->has(SearchManager::class) ? $container->get(SearchManager::class) : null;
        if (!$search instanceof SearchManager) {
            $this->error('SearchManager is not bound: search needs Arcano (ArcanoServiceProvider).');

            return null;
        }
        $entity = $this->argument('entity');
        $index = \is_string($entity) ? $search->indexOf($entity) : null;
        if ($index === null) {
            $this->error(\sprintf('%s is not a #[Searchable] entity class.', \is_string($entity) ? $entity : ''));

            return null;
        }

        return [$search, $index];
    }
}
