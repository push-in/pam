<?php

declare(strict_types=1);

namespace Nimbus\Search\Engines;

use Arcano\Database\Injection\Fragment;
use Nimbus\Database\ArcanoManager;
use Nimbus\Search\SearchEngine;
use Nimbus\Search\SearchHits;
use Nimbus\Search\SearchIndex;

/**
 * Searches the entity table itself with `LIKE` (`ILIKE` on PostgreSQL) on the searched
 * fields, ordered by primary key: for development and tests, without a search server. The
 * query is a literal text (`%` and `_` match themselves). It keeps no index of its own, so
 * indexing, deleting and flushing do nothing.
 */
final readonly class DatabaseEngine implements SearchEngine
{
    public function __construct(private ArcanoManager $arcano)
    {
    }

    public function index(SearchIndex $index, array $documents): void
    {
    }

    public function delete(SearchIndex $index, array $ids): void
    {
    }

    public function search(SearchIndex $index, string $query, array $filters, int $offset, int $limit): SearchHits
    {
        $select = $this->arcano->select($index->role);
        $query = trim($query);
        if ($query !== '') {
            $type = $this->arcano->database()->getType();
            $operator = $type === 'Postgres' ? 'ILIKE' : 'LIKE';
            // An explicit ESCAPE keeps `%` and `_` literal on every driver: only MySQL and
            // PostgreSQL default to a backslash, and SQL Server also reads `[` as a wildcard.
            $pattern = new Fragment(
                "? ESCAPE '!'",
                '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_'] + ($type === 'SQLServer' ? ['[' => '!['] : [])) . '%',
            );
            $select->where(['@or' => array_map(
                static fn (string $field): array => [$field => [$operator => $pattern]],
                $index->fields,
            )]);
        }
        foreach ($filters as $field => $value) {
            $select->where($field, $value);
        }
        $select->orderBy($index->primaryKey);
        $orm = $this->arcano->orm();
        $total = (clone $select)->count();
        $entities = $select->limit(max(0, $limit))->offset(max(0, $offset))->fetchAll();
        $ids = [];
        foreach ($entities as $entity) {
            $id = $index->idOf($entity, $orm);
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return new SearchHits($ids, $total);
    }

    public function flush(SearchIndex $index): void
    {
    }
}
