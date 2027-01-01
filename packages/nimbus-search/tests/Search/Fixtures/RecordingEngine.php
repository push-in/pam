<?php

declare(strict_types=1);

namespace Nimbus\Tests\Search\Fixtures;

use Nimbus\Search\SearchEngine;
use Nimbus\Search\SearchHits;
use Nimbus\Search\SearchIndex;

/** Keeps the documents in memory and records each call, with the transaction level it ran at. */
final class RecordingEngine implements SearchEngine
{
    /** @var array<string, array<string, array<string, mixed>>> index => id => document */
    public array $documents = [];

    /** @var list<string> */
    public array $calls = [];

    /** @param \Closure(): int $level */
    public function __construct(private readonly \Closure $level)
    {
    }

    public function index(SearchIndex $index, array $documents): void
    {
        foreach ($documents as $document) {
            $this->documents[$index->name][(string) $document['id']] = $document;
            $this->calls[] = 'index:' . $document['id'] . '@' . ($this->level)();
        }
    }

    public function delete(SearchIndex $index, array $ids): void
    {
        foreach ($ids as $id) {
            unset($this->documents[$index->name][(string) $id]);
            $this->calls[] = 'delete:' . $id . '@' . ($this->level)();
        }
    }

    public function search(SearchIndex $index, string $query, array $filters, int $offset, int $limit): SearchHits
    {
        $ids = array_keys($this->documents[$index->name] ?? []);

        return new SearchHits(array_slice($ids, $offset, $limit), count($ids));
    }

    public function flush(SearchIndex $index): void
    {
        $this->documents[$index->name] = [];
    }
}
