<?php

declare(strict_types=1);

namespace Nimbus\Search\Console;

/** @internal */
final class FlushCommand extends SearchCommand
{
    protected $signature = 'search:flush {entity : The #[Searchable] entity class}';

    protected $description = 'Removes every document of a searchable class from its search index.';

    public function handle(): int
    {
        $target = $this->target();
        if ($target === null) {
            return self::FAILURE;
        }
        [$search, $index] = $target;
        $search->engine()->flush($index);
        $this->info("Flushed the {$index->name} index.");

        return self::SUCCESS;
    }
}
