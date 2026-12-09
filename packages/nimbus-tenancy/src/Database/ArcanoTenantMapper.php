<?php

declare(strict_types=1);

namespace Nimbus\Database;

use Arcano\ORM\Command\CommandInterface;
use Arcano\ORM\Command\ScopeCarrierInterface;
use Arcano\ORM\Heap\Node;
use Arcano\ORM\Heap\State;
use Arcano\ORM\Mapper\Mapper;

/**
 * Mapper of tenant-protected roles: new entities get the current tenant; updates and deletes
 * only reach entities of the current tenant, which cannot move to another one.
 */
class ArcanoTenantMapper extends Mapper
{
    private ?string $tenantField = null;

    public function queueCreate(object $entity, Node $node, State $state): CommandInterface
    {
        $scope = $this->source->getScope();
        if ($scope instanceof ArcanoTenantScope) {
            $scope->assign($state, $this->tenantField($scope));
        }
        return parent::queueCreate($entity, $node, $state);
    }

    public function queueUpdate(object $entity, Node $node, State $state): CommandInterface
    {
        $scope = $this->source->getScope();
        if (!$scope instanceof ArcanoTenantScope) {
            return parent::queueUpdate($entity, $node, $state);
        }
        $field = $this->tenantField($scope);
        $tenant = $scope->owned($state->getTransactionData()[$field] ?? null);
        $scope->keep($state->getData()[$field] ?? null);
        $command = parent::queueUpdate($entity, $node, $state);
        if ($command instanceof ScopeCarrierInterface) {
            $command->setScope($field, $tenant);
        }
        return $command;
    }

    public function queueDelete(object $entity, Node $node, State $state): CommandInterface
    {
        $scope = $this->source->getScope();
        if (!$scope instanceof ArcanoTenantScope) {
            return parent::queueDelete($entity, $node, $state);
        }
        $field = $this->tenantField($scope);
        $tenant = $scope->owned($node->getData()[$field] ?? null);
        $command = parent::queueDelete($entity, $node, $state);
        if ($command instanceof ScopeCarrierInterface) {
            $command->setScope($field, $tenant);
        }
        return $command;
    }

    /**
     * The entity field mapped to the tenant column: `tenantId` for
     * `#[Column(name: 'tenant_id')] $tenantId`. The column may also be given as the field name.
     */
    private function tenantField(ArcanoTenantScope $scope): string
    {
        if ($this->tenantField !== null) {
            return $this->tenantField;
        }
        $column = $scope->column();
        $field = array_search($column, $this->columns, true);
        if (!is_string($field)) {
            $field = isset($this->columns[$column]) ? $column : null;
        }
        if ($field === null) {
            throw new \LogicException("The tenant column {$column} is not a column of {$this->role}.");
        }
        return $this->tenantField = $field;
    }
}
