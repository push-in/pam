<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

/** A registered passkey as listed to its owner (no key material). */
final readonly class Passkey
{
    public function __construct(
        public string $id,
        public string $name,
        public int $createdAt,
        public ?int $lastUsedAt,
        public ?bool $backedUp,
    ) {
    }

    /** @return array{id: string, name: string, created_at: int, last_used_at: ?int, backed_up: ?bool} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'created_at' => $this->createdAt,
            'last_used_at' => $this->lastUsedAt,
            'backed_up' => $this->backedUp,
        ];
    }
}
