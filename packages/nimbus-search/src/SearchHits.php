<?php

declare(strict_types=1);

namespace Nimbus\Search;

/** Primary keys an engine found, in the order of relevance, and the total of matches. */
final readonly class SearchHits
{
    /** @param list<int|string> $ids */
    public function __construct(public array $ids, public int $total)
    {
    }
}
