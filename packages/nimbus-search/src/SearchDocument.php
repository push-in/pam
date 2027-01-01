<?php

declare(strict_types=1);

namespace Nimbus\Search;

/**
 * Optional on a {@see Searchable} entity: builds the document sent to the index. The primary
 * key is added under `id`; the filterable fields must be in the returned array.
 */
interface SearchDocument
{
    /** @return array<string, scalar|list<scalar>|null> */
    public function toSearchDocument(): array;
}
