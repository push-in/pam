<?php

declare(strict_types=1);

namespace Nimbus\Search;

use Arcano\Database\Database;
use Arcano\ORM\SchemaInterface;
use Nimbus\Database\ArcanoManager;
use Nimbus\Jobs\JobDispatcher;
use Nimbus\Search\Jobs\SyncSearchDocument;

/**
 * The search engine of the application with the Arcano entities it indexes. Entity writes
 * reach the engine only once committed: right away, or through the queue when a
 * `JobDispatcher` is given ({@see SyncSearchDocument}).
 */
final class SearchManager
{
    /** @var array<string, SearchIndex|false> */
    private array $indexes = [];

    public function __construct(
        private readonly SearchEngine $engine,
        private readonly ArcanoManager $arcano,
        private readonly ?JobDispatcher $jobs = null,
    ) {
    }

    public function engine(): SearchEngine
    {
        return $this->engine;
    }

    public function arcano(): ArcanoManager
    {
        return $this->arcano;
    }

    /** The index of a #[Searchable] entity class, or null for any other class. */
    public function indexOf(string $class): ?SearchIndex
    {
        if (!isset($this->indexes[$class])) {
            $this->indexes[$class] = SearchIndex::of($class, $this->arcano->orm()) ?? false;
        }
        $index = $this->indexes[$class];

        return $index === false ? null : $index;
    }

    /**
     * Mirrors a written entity to its index once the write is committed: the document of a
     * stored entity, or its removal. Does nothing for a class without #[Searchable].
     */
    public function sync(object $entity, bool $deleted): void
    {
        $orm = $this->arcano->orm();
        // A loaded entity is an Arcano proxy subclass, which does not carry the attribute.
        $class = $orm->getSchema()->define($orm->resolveRole($entity), SchemaInterface::ENTITY);
        $index = \is_string($class) ? $this->indexOf($class) : null;
        if ($index === null) {
            return;
        }
        $id = $index->idOf($entity, $orm);
        if ($id === null) {
            return;
        }
        // The document is read now, from the values just written, and sent after the commit.
        $document = $deleted ? null : $index->documentOf($entity, $orm);
        $this->afterCommit($index, function () use ($index, $id, $document): void {
            if ($this->jobs !== null) {
                $this->jobs->dispatch(new SyncSearchDocument($index->class, $id));
            } elseif ($document === null) {
                $this->engine->delete($index, [$id]);
            } else {
                $this->engine->index($index, [$document]);
            }
        });
    }

    /**
     * Sends the current state of one stored entity to its index, or removes it when it no
     * longer exists (the queued job reads the row when it runs).
     */
    public function refresh(SearchIndex $index, int|string $id): void
    {
        $entity = $this->arcano->repository($index->role)->findByPK($id);
        if ($entity === null) {
            $this->engine->delete($index, [$id]);

            return;
        }
        $this->engine->index($index, [$index->documentOf($entity, $this->arcano->orm())]);
    }

    /**
     * Sends every stored entity of the index in batches of `$batch`, by ascending primary key,
     * and returns how many were sent. The identity map is cleared after each batch, so memory
     * stays flat however many rows the table holds: run it from the console, not in a request
     * whose entities are still in use. `$progress` gets the running total.
     *
     * @param (\Closure(int): void)|null $progress
     */
    public function import(SearchIndex $index, int $batch = 500, ?\Closure $progress = null): int
    {
        if ($batch < 1) {
            throw new \InvalidArgumentException('The import batch holds at least one entity.');
        }
        $orm = $this->arcano->orm();
        $total = 0;
        $last = null;
        do {
            $select = $this->arcano->select($index->role)->orderBy($index->primaryKey)->limit($batch);
            if ($last !== null) {
                $select->where($index->primaryKey, '>', $last);
            }
            $documents = [];
            foreach ($select->fetchAll() as $entity) {
                $documents[] = $index->documentOf($entity, $orm);
                $last = $index->idOf($entity, $orm);
            }
            $this->engine->index($index, $documents);
            $total += \count($documents);
            $orm->getHeap()->clean();
            if ($documents !== [] && $progress !== null) {
                $progress($total);
            }
        } while (\count($documents) === $batch);

        return $total;
    }

    /** @param \Closure(): void $callback */
    private function afterCommit(SearchIndex $index, \Closure $callback): void
    {
        $database = $this->arcano->orm()->getSource($index->role)->getDatabase();
        if (!$database instanceof Database) {
            throw new \LogicException("The database of {$index->class} does not support afterCommit() callbacks.");
        }
        $database->afterCommit($callback);
    }
}
