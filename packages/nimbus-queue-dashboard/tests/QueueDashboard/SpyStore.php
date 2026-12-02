<?php

declare(strict_types=1);

namespace Nimbus\Tests\QueueDashboard;

use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Store;

/** A memory store that logs writes and can be made to fail. */
final class SpyStore implements Store
{
    /** @var list<string> */
    public array $writes = [];
    /** @var array<string, ?int> TTL passed to add(), by key. */
    public array $ttls = [];
    public int $reads = 0;
    public bool $failing = false;
    private readonly MemoryStore $store;

    public function __construct()
    {
        $this->store = new MemoryStore();
    }

    public function get(string $key): mixed
    {
        $this->reads++;
        return $this->store->get($key);
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->fail();
        $this->writes[] = "put {$key}";
        $this->store->put($key, $value, $seconds);
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        $this->fail();
        $this->writes[] = "add {$key}";
        $this->ttls[$key] = $seconds;
        return $this->store->add($key, $value, $seconds);
    }

    public function increment(string $key, int $by = 1): int
    {
        $this->fail();
        $this->writes[] = "increment {$key} {$by}";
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

    private function fail(): void
    {
        if ($this->failing) {
            throw new \RuntimeException('Store is down.');
        }
    }
}
