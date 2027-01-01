### Added

- First release. `#[Searchable(index, fields, filterable)]` marks an
  Arcano entity as searchable; `SearchDocument::toSearchDocument()` builds a custom document.
- Created, updated and deleted entities reach the index only once the write is committed
  (`Database::afterCommit()` of `pushinbr/arcano` 0.2.16): right away outside a transaction,
  after the commit inside one, never after a rollback. With a `JobDispatcher` in the
  container, the update is a queued `SyncSearchDocument` job that reads the row when it runs.
- `Search::query(Product::class, 'text')->where('status', 'active')->paginate(20, $request)`
  returns the Arcano entities in the engine's order, with the `meta` and `links` of
  `Nimbus\Pagination\Page`; only `filterable` fields accept `where()`.
- Drivers: `meilisearch` (`meilisearch/meilisearch-php` ^1.17 over the Nimbus HTTP client,
  `SEARCH_DRIVER`, `MEILISEARCH_HOST`, `MEILISEARCH_KEY`) and `database` (`LIKE` on the entity
  table with an `ESCAPE` clause, literal `%` and `_`, for development and tests).
- `search:import <Entity>` sends the stored entities in batches (500 by default) with flat
  memory; `search:flush <Entity>` empties the index.
