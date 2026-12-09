<?php

declare(strict_types=1);

namespace Product\Contracts;

final readonly class ProductMutationReceipt
{
    public function __construct(
        public ContractVersion $version,
        public ProductMutationKind $kind,
        public MutationResultState $state,
        public string $idempotencyKey,
    ) {
        new ProductMutation($this->version, $this->kind, $this->idempotencyKey);
    }

    public static function accepted(ProductMutation $mutation): self
    {
        return new self($mutation->version, $mutation->kind, MutationResultState::Accepted, $mutation->idempotencyKey);
    }

    /** @param array<array-key, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $versionCode = $payload['versionCode'] ?? null;
        $kindCode = $payload['mutationKindCode'] ?? null;
        $stateCode = $payload['mutationStateCode'] ?? null;
        $idempotencyKey = $payload['idempotencyKey'] ?? null;
        if (!is_int($versionCode) || !is_int($kindCode) || !is_int($stateCode) || !is_string($idempotencyKey)) {
            throw new \UnexpectedValueException('Product mutation receipt is incompatible with this application.');
        }

        $version = ContractVersion::tryFrom($versionCode);
        $kind = ProductMutationKind::tryFrom($kindCode);
        $state = MutationResultState::tryFrom($stateCode);
        if ($version === null || $kind === null || $state === null) {
            throw new \UnexpectedValueException('Product mutation receipt uses unsupported contract codes.');
        }

        return new self($version, $kind, $state, $idempotencyKey);
    }

    /** @return array{versionCode: int, mutationKindCode: int, mutationStateCode: int, idempotencyKey: string} */
    public function toArray(): array
    {
        return [
            'versionCode' => $this->version->value,
            'mutationKindCode' => $this->kind->value,
            'mutationStateCode' => $this->state->value,
            'idempotencyKey' => $this->idempotencyKey,
        ];
    }
}
