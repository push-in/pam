<?php

declare(strict_types=1);

namespace Nimbus\Database;

use Arcano\ORM\EntityManager;
use Arcano\ORM\Heap\Node;
use Arcano\ORM\ORMInterface;
use Arcano\ORM\Transaction\RunnerInterface;
use Arcano\ORM\Transaction\StateInterface;

/**
 * The unit of work `ArcanoManager::entityManager()` returns once an `EntityObserver` is
 * registered: it remembers the entities given to persist() and delete() with the values
 * loaded before, and reports them to the observers after a successful run(). Entities
 * reached only through a cascade are not reported.
 *
 * @internal Implementation detail of Nimbus, excluded from the semver promise; use the public API that wraps it.
 */
final class ObservedEntityManager extends EntityManager
{
    /** @var \SplObjectStorage<object, array{bool, array<string, mixed>}> Delete flag and values before. */
    private \SplObjectStorage $pending;

    /** @param list<EntityObserver> $observers */
    public function __construct(private readonly ORMInterface $observedOrm, private readonly array $observers)
    {
        $this->pending = new \SplObjectStorage();
        parent::__construct($observedOrm);
    }

    public function persist(object $entity, bool $cascade = true): static
    {
        parent::persist($entity, $cascade);
        $this->remember($entity, false);
        return $this;
    }

    public function persistState(object $entity, bool $cascade = true): static
    {
        parent::persistState($entity, $cascade);
        $this->remember($entity, false);
        return $this;
    }

    public function delete(object $entity, bool $cascade = true): static
    {
        parent::delete($entity, $cascade);
        $this->remember($entity, true);
        return $this;
    }

    public function run(bool $throwException = true, ?RunnerInterface $runner = null): StateInterface
    {
        $pending = $this->pending;
        $this->pending = new \SplObjectStorage();
        $state = parent::run($throwException, $runner);
        if (!$state->isSuccess()) {
            return $state;
        }
        $changes = [];
        foreach ($pending as $entity) {
            [$deleted, $before] = $pending[$entity];
            $role = $this->observedOrm->resolveRole($entity);
            if ($deleted) {
                $changes[] = new EntityChange(EntityChangeType::Deleted, $role, $entity, $before, []);
                continue;
            }
            $after = $this->observedOrm->getMapper($entity)->fetchFields($entity);
            $change = new EntityChange($before === [] ? EntityChangeType::Created : EntityChangeType::Updated, $role, $entity, $before, $after);
            if ($change->type === EntityChangeType::Created || $change->changedFields() !== []) {
                $changes[] = $change;
            }
        }
        foreach ($changes as $change) {
            foreach ($this->observers as $observer) {
                $observer->observed($change);
            }
        }
        return $state;
    }

    public function clean(bool $cleanHeap = false): static
    {
        $this->pending = new \SplObjectStorage();
        return parent::clean($cleanHeap);
    }

    private function remember(object $entity, bool $deleted): void
    {
        if ($this->pending->offsetExists($entity)) {
            $this->pending[$entity] = [$deleted, $this->pending[$entity][1]];
            return;
        }
        $node = $this->observedOrm->getHeap()->get($entity);
        $before = $node === null || $node->getStatus() === Node::NEW ? [] : $node->getData();
        /** @var array<string, mixed> $before */
        $this->pending[$entity] = [$deleted, $before];
    }
}
