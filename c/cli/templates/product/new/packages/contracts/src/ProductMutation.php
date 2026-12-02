<?php

declare(strict_types=1);

namespace Product\Contracts;

final readonly class ProductMutation
{
    public function __construct(
        public ContractVersion $version,
        public ProductMutationKind $kind,
        public string $idempotencyKey,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/', $this->idempotencyKey) !== 1) {
            throw new \InvalidArgumentException('Idempotency key is invalid.');
        }
    }

    public static function checkIn(string $idempotencyKey): self
    {
        return new self(ContractVersion::V1, ProductMutationKind::CheckIn, $idempotencyKey);
    }

    /** @param array<array-key, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $versionCode = $payload['versionCode'] ?? null;
        $kindCode = $payload['mutationKindCode'] ?? null;
        $idempotencyKey = $payload['idempotencyKey'] ?? null;
        if (!is_int($versionCode) || !is_int($kindCode) || !is_string($idempotencyKey)) {
            throw new \UnexpectedValueException('Product mutation is incompatible with this application.');
        }

        $version = ContractVersion::tryFrom($versionCode);
        $kind = ProductMutationKind::tryFrom($kindCode);
        if ($version === null || $kind === null) {
            throw new \UnexpectedValueException('Product mutation uses unsupported contract codes.');
        }

        return new self($version, $kind, $idempotencyKey);
    }

    /** @return array{versionCode: int, mutationKindCode: int, idempotencyKey: string} */
    public function toArray(): array
    {
        return [
            'versionCode' => $this->version->value,
            'mutationKindCode' => $this->kind->value,
            'idempotencyKey' => $this->idempotencyKey,
        ];
    }
}
