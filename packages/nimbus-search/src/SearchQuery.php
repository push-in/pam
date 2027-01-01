<?php

declare(strict_types=1);

namespace Nimbus\Search;

use Arcano\Database\Injection\Parameter;
use Nimbus\Pagination\Page;
use Pam\Http\Request;

/**
 * A text search over one #[Searchable] entity class, with equality filters on its filterable
 * fields. The engine finds the primary keys; the entities are loaded from Arcano and kept in
 * the engine's order.
 *
 * @template T of object
 */
final class SearchQuery
{
    /** @var array<string, scalar|null> */
    private array $filters = [];

    public function __construct(
        private readonly SearchManager $search,
        private readonly SearchIndex $index,
        private readonly string $text,
    ) {
    }

    /**
     * Keeps the entities whose `$field` equals `$value`. The field must be listed in
     * #[Searchable(filterable: ...)].
     *
     * @return $this
     */
    public function where(string $field, string|int|float|bool|null $value): self
    {
        if (!\in_array($field, $this->index->filterable, true)) {
            throw new \InvalidArgumentException("{$field} is not a filterable field of the {$this->index->name} search index.");
        }
        $this->filters[$field] = $value;

        return $this;
    }

    /**
     * Up to `$limit` matching entities from `$offset`, most relevant first.
     *
     * @return list<T>
     */
    public function get(int $limit = 20, int $offset = 0): array
    {
        return $this->load($this->search->engine()->search($this->index, $this->text, $this->filters, max(0, $offset), max(0, $limit))->ids);
    }

    /**
     * One page of matching entities, with the `meta` and `links` of `Nimbus\Pagination\Page`.
     * The page number and `per_page` come from the query string of `$request`.
     *
     * @return Page<T>
     */
    public function paginate(int $perPage, Request $request): Page
    {
        $query = $request->query();
        $perPage = max(1, min(100, self::integer($query['per_page'] ?? null) ?? $perPage));
        $page = max(1, self::integer($query['page'] ?? null) ?? 1);
        $hits = $this->search->engine()->search($this->index, $this->text, $this->filters, ($page - 1) * $perPage, $perPage);
        $last = max(1, (int) ceil($hits->total / $perPage));
        $link = static fn (int $number): string => $request->path . '?' . http_build_query(['page' => $number] + $query);

        return new Page($this->load($hits->ids), [
            'current_page' => $page,
            'per_page' => $perPage,
            'last_page' => $last,
            'total' => $hits->total,
        ], [
            'first' => $link(1),
            'prev' => $page > 1 ? $link($page - 1) : null,
            'next' => $page < $last ? $link($page + 1) : null,
            'last' => $link($last),
        ]);
    }

    /**
     * @param list<int|string> $ids
     * @return list<T>
     */
    private function load(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $orm = $this->search->arcano()->orm();
        $found = [];
        foreach ($this->search->arcano()->select($this->index->role)->where([$this->index->primaryKey => ['in' => new Parameter($ids)]])->fetchAll() as $entity) {
            $found[(string) $this->index->idOf($entity, $orm)] = $entity;
        }
        $entities = [];
        // In the engine's order; an id the index still holds but the table no longer has is skipped.
        foreach ($ids as $id) {
            if (isset($found[(string) $id])) {
                /** @var T $entity */
                $entity = $found[(string) $id];
                $entities[] = $entity;
            }
        }

        return $entities;
    }

    private static function integer(mixed $value): ?int
    {
        return \is_string($value) && preg_match('/^[1-9][0-9]{0,8}$/D', $value) === 1 ? (int) $value : null;
    }
}
