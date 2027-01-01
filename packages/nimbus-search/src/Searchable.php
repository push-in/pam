<?php

declare(strict_types=1);

namespace Nimbus\Search;

use Attribute;

/**
 * Marks an Arcano entity as searchable: its writes are mirrored to the search index
 * `$index`, and `Search::query()` finds it by the text of `$fields`.
 *
 * ```php
 * #[Searchable(index: 'products', fields: ['name', 'description'], filterable: ['status'])]
 * final class Product { ... }
 * ```
 *
 * The document holds the primary key, `$fields` and `$filterable`; implement
 * {@see SearchDocument} to build it yourself.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Searchable
{
    /**
     * @param non-empty-string $index name of the index (Meilisearch index uid)
     * @param list<non-empty-string> $fields entity fields searched for the query text (at least one)
     * @param list<non-empty-string> $filterable entity fields `SearchQuery::where()` can filter on
     */
    public function __construct(
        public string $index,
        public array $fields,
        public array $filterable = [],
    ) {
        if (preg_match('/^[A-Za-z0-9_-]{1,400}$/D', $index) !== 1) {
            throw new \InvalidArgumentException("The search index name {$index} must use only letters, digits, - and _.");
        }
        if ($fields === []) {
            throw new \InvalidArgumentException("The search index {$index} needs at least one field.");
        }
        foreach ([...$fields, ...$filterable] as $field) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field) !== 1) {
                throw new \InvalidArgumentException("{$field} is not an entity field name (letters, digits and _).");
            }
        }
    }
}
