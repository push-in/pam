# pushinbr/nimbus-redis

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/redis.md)

Redis connections and the Redis drivers of Nimbus: cache, locks, sessions, rate limits, idempotency, queue and scheduler lock.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the Redis support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-redis
```

```php
use Nimbus\Cache\Repository;
use Nimbus\Redis\RedisCacheStore;
use Nimbus\Redis\RedisPool;

$cache = new Repository(new RedisCacheStore(RedisPool::fromEnvironment()));
```

Documentation: [docs/nimbus/redis.md](https://github.com/push-in/pam/blob/main/docs/nimbus/redis.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-redis`); `push-in/nimbus-redis` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-redis
```

## License

Apache-2.0. See [LICENSE](LICENSE).
