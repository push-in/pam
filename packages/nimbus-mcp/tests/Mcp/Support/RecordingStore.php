<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp\Support;

use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Store;

/** MemoryStore that remembers the keys written to it. */
final class RecordingStore implements Store
{
    /** @var array<string, true> */
    public array $written = [];

    private MemoryStore $store;

    public function __construct()
    {
        $this->store = new MemoryStore();
    }

    public function get(string $key): mixed
    {
        return $this->store->get($key);
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->written[$key] = true;
        $this->store->put($key, $value, $seconds);
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        $this->written[$key] = true;

        return $this->store->add($key, $value, $seconds);
    }

    public function increment(string $key, int $by = 1): int
    {
        return $this->store->increment($key, $by);
    }

    public function forget(string $key): void
    {
        $this->store->forget($key);
    }

    public function flush(): void
    {
        $this->store->flush();
    }

    /** @return list<string> keys currently holding a value */
    public function keys(): array
    {
        return array_values(array_filter(array_keys($this->written), fn (string $key): bool => $this->store->get($key) !== null));
    }
}
