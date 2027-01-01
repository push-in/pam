<?php

declare(strict_types=1);

namespace Nimbus\Search;

/** Stores the documents of the searchable entities and finds them by text. */
interface SearchEngine
{
    /**
     * Adds or replaces documents (each holds the primary key under `id`).
     *
     * @param list<array<string, mixed>> $documents
     */
    public function index(SearchIndex $index, array $documents): void;

    /** @param list<int|string> $ids */
    public function delete(SearchIndex $index, array $ids): void;

    /**
     * @param array<string, scalar|null> $filters filterable field => value (equality)
     */
    public function search(SearchIndex $index, string $query, array $filters, int $offset, int $limit): SearchHits;

    /** Removes every document of the index. */
    public function flush(SearchIndex $index): void;
}
