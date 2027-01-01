# pushinbr/nimbus-search

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/search.md)

Full-text search for [Nimbus](https://github.com/push-in/pam/tree/main/packages/nimbus)
applications. Mark an Arcano entity `#[Searchable]`: every committed create, update and delete
reaches the search index, and `Search::query()` returns the matching entities, filtered and
paginated. The engine is [Meilisearch](https://www.meilisearch.com) through its official PHP SDK,
or the application's own database for development and tests.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then add the package to a
Nimbus application that uses Arcano:

```bash
pam composer require pushinbr/nimbus-search
```

Requires PHP 8.4, `pushinbr/nimbus` 0.8.21 and `pushinbr/arcano` 0.2.16 or newer.

```php
use Nimbus\Search\Search;
use Nimbus\Search\Searchable;
use Pam\Http\Request;

#[Searchable(index: 'products', fields: ['name', 'description'], filterable: ['status'])]
class Product
{
    public ?int $id = null;
    public string $name = '';
    public string $description = '';
    public string $status = 'active';
}

// A route: entities in relevance order, with page meta and links.
$app->get('/products/search', fn (Request $request) => Search::query(Product::class, $request->query()['q'] ?? '')
    ->where('status', 'active')
    ->paginate(20, $request));
```

The service provider is discovered from Composer: it registers the observer that keeps the index
in sync, the `search:import` and `search:flush` commands, and the default manager of
`Search::query()`. Without configuration the `database` driver searches the entity table itself.
For Meilisearch, set the environment and import what is already stored:

```bash
SEARCH_DRIVER=meilisearch MEILISEARCH_HOST=http://127.0.0.1:7700 MEILISEARCH_KEY=... \
  pam bin/nimbus search:import 'App\Entity\Product'
```

## How it works

- **After the commit, never inside the transaction.** The observer reads the document from the
  values just written and hands it over with `Database::afterCommit()`: right away outside a
  transaction, after the outermost commit inside one, and never if the transaction rolls back.
- **With a queue.** When the container has a `Nimbus\Jobs\JobDispatcher`, the committed write
  becomes a `SyncSearchDocument` job that reads the row when it runs (and removes the document
  if the row is gone). List `Nimbus\Search\Jobs\SyncSearchDocument::class` in your `JobCodec`.
- **Results from Arcano.** The engine returns primary keys; the entities are loaded with one
  `IN` query and kept in the engine's order. A key the index still holds but the table no longer
  has is skipped.
- **Filters.** `where($field, $value)` is an equality on a field listed in `filterable`; any
  other field throws. Meilisearch gets a quoted, escaped filter expression.
- **Meilisearch settings.** Before the first write of a process to an index, the driver sets the
  index's `searchableAttributes` (`fields`) and `filterableAttributes` (`filterable`).
  Meilisearch applies writes asynchronously: a document is searchable once its task is processed.
- **The key.** `MEILISEARCH_KEY` only goes into the `Authorization` header of each request. It
  is never logged; an unreachable server raises an error that names the host, not the key. Use a
  key limited to the indexes and actions the application needs, not the master key.
- **Import.** `search:import` reads the table by ascending primary key in batches (`--batch=500`)
  and clears Arcano's identity map after each batch: 10,000 rows import with flat memory.
- **The `database` driver** runs `LIKE ... ESCAPE` (`ILIKE` on PostgreSQL) on the searched
  fields, ordered by primary key, with `%`, `_` (and `[` on SQL Server) matching themselves on
  every driver. Counting and paging stay in SQL. It has no relevance ranking: use it for
  development and tests.

### Meilisearch in production

- Run `search:import` for each searchable entity on the first deploy: until the index exists,
  a search with a filter fails with `Index ... not found`.
- Without a queue, the index is written in the request, after the commit. If Meilisearch is
  down, the row is saved and the request still fails with the engine's error. Register a
  `JobDispatcher` so the update becomes a job that is retried instead.
- Meilisearch counts at most `pagination.maxTotalHits` matches (1000 by default), so `total` and
  `last_page` stop there. Raise it in the index settings if you page deeper.

## Not included

- Typesense, Elasticsearch or OpenSearch drivers, facets, geo search and synonyms: bind your own
  `Nimbus\Search\SearchEngine` in the container to use another engine.

## Evaluated packages

Checked on 2026-12-27 (Packagist, GitHub, `composer audit`: no advisories).

| Package | License | Why | Notes |
| --- | --- | --- | --- |
| `meilisearch/meilisearch-php` ^1.17 | MIT | The official Meilisearch SDK: documents, settings, search | 1.17.0 on 2026-08-04, ~2.3M downloads/month, 761 stars. The 2.0 line is still in beta. No Packagist advisory. |
| `psr/http-client` ^1.0 | MIT | The PSR-18 interface the SDK takes; this package implements it over `Nimbus\Http\Client` | PHP-FIG. |
| `pushinbr/pam-http-psr` ^1.0 | Apache-2.0 | PSR-7/PSR-17 factories for the SDK, so php-http discovery never runs | Same monorepo. |
| `php-http/discovery` | MIT | Required by the SDK; not used, the client and factories are passed in | It is also a Composer plugin, which this package does not need: leave it denied in `allow-plugins`. |

Laravel Scout is coupled to Eloquent, so it is not a dependency; the API follows its shape.
`typesense/typesense-php` (Apache-2.0) can be a second driver if users ask for it.

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam) monorepo
(`packages/nimbus-search`); `push-in/nimbus-search` is a read-only split. Its tests share the
runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-search
```

The Meilisearch driver is tested against recorded answers of the Meilisearch API through
`Http::fake()`, and against a real server when `NIMBUS_TEST_MEILISEARCH=http://host:7700` is set
and the suite runs inside the PAM runtime (`pam vendor/bin/phpunit`), whose HTTP client the
driver uses. To check the package on the PAM runtime over real HTTP, run
`PAM_BINARY=/path/to/pam tests/e2e/run.sh` from `packages/nimbus-search`.

## License

Apache-2.0. See [LICENSE](LICENSE).
