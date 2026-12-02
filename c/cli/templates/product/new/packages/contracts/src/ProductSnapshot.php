<?php

declare(strict_types=1);

namespace Product\Contracts;

final readonly class ProductSnapshot
{
    public function __construct(
        public ContractVersion $version,
        public ProductSurface $surface,
        public ReadinessState $state,
        public string $headline,
    ) {
        if (trim($this->headline) === '' || mb_strlen($this->headline) > 120) {
            throw new \InvalidArgumentException('Headline must contain 1 to 120 characters.');
        }
    }

    public static function operational(ProductSurface $surface): self
    {
        return new self(ContractVersion::V1, $surface, ReadinessState::Operational, 'All systems ready');
    }

    /** @param array<array-key, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $versionCode = $payload['versionCode'] ?? null;
        $surfaceCode = $payload['surfaceCode'] ?? null;
        $stateCode = $payload['stateCode'] ?? null;
        $headline = $payload['headline'] ?? null;

        if (!is_int($versionCode) || !is_int($surfaceCode) || !is_int($stateCode) || !is_string($headline)) {
            throw new \UnexpectedValueException('Product snapshot is incompatible with this application.');
        }

        $version = ContractVersion::tryFrom($versionCode);
        $surface = ProductSurface::tryFrom($surfaceCode);
        $state = ReadinessState::tryFrom($stateCode);

        if ($version === null || $surface === null || $state === null) {
            throw new \UnexpectedValueException('Product snapshot uses unsupported contract codes.');
        }

        return new self($version, $surface, $state, $headline);
    }

    /** @return array{versionCode: int, surfaceCode: int, stateCode: int, headline: string} */
    public function toArray(): array
    {
        return [
            'versionCode' => $this->version->value,
            'surfaceCode' => $this->surface->value,
            'stateCode' => $this->state->value,
            'headline' => $this->headline,
        ];
    }
}
