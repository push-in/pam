<?php

declare(strict_types=1);

namespace Nimbus\Search\Console;

/** @internal */
final class ImportCommand extends SearchCommand
{
    protected $signature = 'search:import {entity : The #[Searchable] entity class} {--batch=500 : Entities sent per request}';

    protected $description = 'Sends every stored entity of a searchable class to its search index, in batches.';

    public function handle(): int
    {
        $batch = $this->option('batch');
        if (!\is_string($batch) || preg_match('/^[1-9]\d{0,4}$/D', $batch) !== 1) {
            $this->error('--batch must be a number from 1 to 99999.');

            return self::INVALID;
        }
        $target = $this->target();
        if ($target === null) {
            return self::FAILURE;
        }
        [$search, $index] = $target;
        $imported = $search->import($index, (int) $batch, function (int $total): void {
            $this->line(\sprintf('Imported %d (memory %.1f MB).', $total, memory_get_usage() / 1048576));
        });
        $this->info("Imported {$imported} into the {$index->name} index.");

        return self::SUCCESS;
    }
}
