<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp\Support;

use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Store;

use function Pam\Async\delay;

/**
 * MemoryStore that waits before every operation, as the nimbus-redis client does on its
 * socket: in a fiber, PAM's runtime suspends it with a timer until the socket is ready.
 */
final class SuspendingStore implements Store
{
    public int $waits = 0;

    private MemoryStore $store;

    public function __construct()
    {
        $this->store = new MemoryStore();
    }

    public function get(string $key): mixed
    {
        $this->wait();

        return $this->store->get($key);
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->wait();
        $this->store->put($key, $value, $seconds);
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        $this->wait();

        return $this->store->add($key, $value, $seconds);
    }

    public function increment(string $key, int $by = 1): int
    {
        $this->wait();

        return $this->store->increment($key, $by);
    }

    public function forget(string $key): void
    {
        $this->wait();
        $this->store->forget($key);
    }

    public function flush(): void
    {
        $this->wait();
        $this->store->flush();
    }

    private function wait(): void
    {
        ++$this->waits;
        delay(0.001);
    }
}
