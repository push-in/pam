<?php

declare(strict_types=1);

namespace Nimbus\Search\Engines;

use Meilisearch\Client;
use Nimbus\Search\SearchEngine;
use Nimbus\Search\SearchHits;
use Nimbus\Search\SearchIndex;
use Nimbus\Search\Support\NimbusPsr18Client;
use Pam\Http\Psr7\Factory;

/**
 * Meilisearch through the official SDK (`meilisearch/meilisearch-php`) over the Nimbus HTTP
 * client. Before the first write to an index in a process, it sets the index's searchable and
 * filterable attributes from #[Searchable]. Meilisearch applies writes asynchronously: a
 * document is searchable once its task is processed, usually within milliseconds.
 */
final class MeilisearchEngine implements SearchEngine
{
    /** @var array<string, true> indexes whose settings this process already sent */
    private array $configured = [];

    public function __construct(private readonly Client $client)
    {
    }

    /**
     * An engine for the server at `$url`. The key goes only into the Authorization header of
     * each request: pass it from the environment, never from code or logs.
     */
    public static function connect(string $url, #[\SensitiveParameter] ?string $key = null, float $timeout = 10.0): self
    {
        $factory = new Factory();

        return new self(new Client($url, $key, new NimbusPsr18Client($timeout, $factory), $factory, [], $factory));
    }

    public function index(SearchIndex $index, array $documents): void
    {
        if ($documents === []) {
            return;
        }
        $this->configure($index);
        $this->client->index($index->name)->addDocuments($documents, 'id');
    }

    public function delete(SearchIndex $index, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->client->index($index->name)->deleteDocuments($ids);
    }

    public function search(SearchIndex $index, string $query, array $filters, int $offset, int $limit): SearchHits
    {
        $parameters = ['attributesToRetrieve' => ['id']];
        if ($filters !== []) {
            $parameters['filter'] = self::filter($filters);
        }
        if ($limit > 0 && $offset % $limit === 0) {
            // Page parameters make Meilisearch count every match (totalHits), as pagination needs.
            $parameters += ['page' => intdiv($offset, $limit) + 1, 'hitsPerPage' => $limit];
        } else {
            $parameters += ['offset' => $offset, 'limit' => $limit];
        }
        $result = $this->client->index($index->name)->search($query, $parameters);
        $ids = [];
        foreach ($result->getHits() as $hit) {
            $id = $hit['id'] ?? null;
            if (\is_int($id) || (\is_string($id) && $id !== '')) {
                $ids[] = $id;
            }
        }

        return new SearchHits($ids, $result->getTotalHits() ?? $result->getEstimatedTotalHits() ?? \count($ids));
    }

    public function flush(SearchIndex $index): void
    {
        $this->client->index($index->name)->deleteAllDocuments();
    }

    private function configure(SearchIndex $index): void
    {
        if (isset($this->configured[$index->name])) {
            return;
        }
        $this->client->index($index->name)->updateSettings([
            'searchableAttributes' => $index->fields,
            'filterableAttributes' => $index->filterable,
        ]);
        $this->configured[$index->name] = true;
    }

    /**
     * A Meilisearch filter expression: equality on each field, joined by AND. Field names come
     * from #[Searchable(filterable: ...)]; values are quoted and escaped.
     *
     * @param array<string, scalar|null> $filters
     */
    public static function filter(array $filters): string
    {
        $conditions = [];
        foreach ($filters as $field => $value) {
            $conditions[] = match (true) {
                $value === null => "{$field} IS NULL",
                \is_bool($value) => $field . ' = ' . ($value ? 'true' : 'false'),
                \is_int($value), \is_float($value) => $field . ' = ' . var_export($value, true),
                default => $field . ' = "' . addcslashes((string) $value, '"\\') . '"',
            };
        }

        return implode(' AND ', $conditions);
    }
}
