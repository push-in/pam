# Redis, cache de resposta, rate limit e idempotência

> Pacote `pushinbr/nimbus-redis` (separado do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-redis`. Namespaces e classes não mudaram.

## Conexão

`Nimbus\Redis\RedisPool` usa o cliente Redis não bloqueante do PAM. Cada comando pega uma conexão ociosa do pool, então Fibers de requisições diferentes nunca dividem um socket no meio de um comando. No máximo `maxIdle` conexões (16 por padrão) ficam abertas entre requisições.

```php
use Nimbus\Redis\RedisPool;

$redis = RedisPool::fromEnvironment();   // REDIS_HOST, REDIS_PORT, REDIS_PASSWORD, REDIS_DB
$app->container()->instance(RedisPool::class, $redis);

$redis->command(['SET', 'greeting', 'olá', 'EX', '60']);
$value = $redis->command(['GET', 'greeting']);
```

`RedisPool` implementa `Nimbus\Redis\Connection` (`command(array $arguments): mixed`), que é o tipo aceito pelos stores Redis abaixo.

Stores Redis disponíveis:

| Classe | Para |
| --- | --- |
| `RedisCacheStore` | cache da aplicação com tags ([Cache](./cache.md)) |
| `RedisRateLimitStore` | `RateLimitMiddleware` |
| `RedisResponseCacheStore` | `ResponseCacheMiddleware` |
| `RedisIdempotencyStore` | `IdempotencyMiddleware` |
| `RedisSessionStore` | sessões web ([Sessão](./sessao.md)) |
| `RedisTokenRevocationStore` | revogação de tokens ([Autenticação](./autenticacao.md)) |
| `RedisOAuthStateStore` | estado do login social |
| `Nimbus\Jobs\RedisJobQueue`, `Nimbus\Scheduling\RedisSchedulerLock` | [Filas e agendador](./filas.md) |
| `Nimbus\Broadcasting\RedisBroadcaster` | broadcasting por pub/sub ([Eventos](./eventos.md#drivers)) |

Os stores em memória (`MemoryRateLimitStore`, `MemoryResponseCacheStore`, `MemoryIdempotencyStore`) têm tamanho limitado e valem só dentro de um worker: servem para desenvolvimento e testes. Com mais de um worker ou servidor, use Redis.

## Rate limit

### Limitadores nomeados (`throttle`)

Para portar o `RateLimiter::for()` e o middleware `throttle` do Laravel: janelas fixas por segundo, minuto, hora ou dia, chave por `by()`, e os cabeçalhos `X-RateLimit-Limit`, `X-RateLimit-Remaining`, e no `429` também `Retry-After` e `X-RateLimit-Reset`.

```php
use Nimbus\RateLimit\Limit;
use Pam\Http\Request;

$app->rateLimiter()
    ->for('orders', fn (Request $request) => Limit::perMinute(120)->by($request->getHeader('x-account') ?? ''))
    ->for('orders-ask', fn (Request $request) => [
        Limit::perMinute(10)->by($request->getHeader('x-account') ?? ''),
        Limit::perDay(500)->by($request->getHeader('x-account') ?? ''),
    ]);

$router->post('ask', AskController::class)->rateLimit('orders-ask');   // throttle:orders-ask
$router->post('login', LoginController::class)->throttle(3, 1);      // throttle:3,1
$router->middleware('throttle:orders')->group(function ($router) { ... });
```

- `throttle($tentativas, $minutos)` conta por rota e por principal autenticado ou, sem principal, por cliente: o IPv4, ou a rede IPv6 /56 ([Limite por cliente](./autenticacao.md#limite-por-cliente)). Um `ClientIpResolver` registrado no container define o prefixo e os proxies confiáveis.
- `Limit::none()` libera a requisição; `->response(fn (Request $r, Response $res, array $headers) => ...)` troca a resposta do `429`.
- Acima do limite sai um `HttpException` `429` (`RateLimited`), no formato do renderer do app (`{"message": "Too Many Attempts."}` com o `LaravelErrorRenderer`).
- Os contadores ficam no `Repository` de cache que o container tiver (`instance(Repository::class, ...)`), senão no `Cache::repository()`. Com `RedisCacheStore`, o limite vale para todos os workers e servidores.
- Cada requisição conta e decide num passo só: o contador soma primeiro (`Repository::incrementWindow()`, um script Lua no `RedisCacheStore`) e a requisição passa só se o valor que ela recebeu está dentro do limite. Assim uma rajada concorrente não passa da checagem antes de ser contada: com `throttle(3, 1)`, 100 requisições simultâneas executam o handler 3 vezes, com 1 ou 8 workers. O primeiro hit abre a janela, e os seguintes nunca a estendem. Uma tentativa recusada também conta, como no `ThrottleRequestsWithRedis` do Laravel.
- Um store de cache próprio conta de forma atômica se implementar `Nimbus\Cache\WindowCounter`; sem isso, o contador funciona, mas uma rajada concorrente pode ler o mesmo valor antes de somar.
- Fora do HTTP, o mesmo `RateLimiter` tem `attempt()`, `hit()`, `tooManyAttempts()`, `remaining()`, `availableIn()` e `clear()`.

### Token bucket

`RateLimitMiddleware` aplica token bucket por chave e responde `429` em problem+json (`RateLimited`), com cabeçalhos de limite, restante e espera.

```php
use Nimbus\Middleware\RateLimitMiddleware;
use Nimbus\Redis\RedisRateLimitStore;

$app->middleware(new RateLimitMiddleware(
    requestsPerSecond: 20,
    burst: 40,
    store: new RedisRateLimitStore($redis),
));
```

Cada consumo é um script Lua atômico. Sem `keyResolver`, a chave é o cliente de `REMOTE_ADDR` por `ClientIpResolver::rateLimitKey()`: o IPv4, ou a rede IPv6 /56. Fora do PAM, atrás de proxy, use um resolver que só confie no proxy que você configurou:

```php
use Nimbus\Http\ClientIpResolver;

$throttle = new RateLimitMiddleware(
    requestsPerSecond: 20,
    burst: 40,
    keyResolver: (new ClientIpResolver(['10.0.0.0/8']))->rateLimitKey(...),
);
```

Use como chave só uma identidade que você verificou. O middleware global roda antes da autenticação: com um cabeçalho cru, como `Authorization`, o cliente escolhe um bucket novo a cada request (e o token vira nome de chave no Redis). Para limitar por usuário, use `->auth()->throttle(...)` num grupo de rotas: depois do `auth()`, o `throttle()` usa como chave o principal autenticado.

O store em memória, padrão do middleware, guarda até `maxBuckets` (65.536). Cheio, descarta os buckets ociosos e depois os usados há mais tempo, e avisa no log, no máximo uma vez por minuto, quando descarta buckets ainda em uso.

Em rotas de login e cadastro, um limite por rota:

```php
$throttle = new RateLimitMiddleware(requestsPerSecond: 1, burst: 10);
$router->post('login', [LoginController::class, 'store'])->middleware($throttle);
```

## Cache de resposta

`ResponseCacheMiddleware` guarda a resposta e a serve até o TTL vencer. A chave padrão é o hash de método, caminho e query string.

```php
use Nimbus\Middleware\ResponseCacheMiddleware;
use Nimbus\Redis\RedisResponseCacheStore;

$cache = new ResponseCacheMiddleware(new RedisResponseCacheStore($redis), ttlSeconds: 30);

$router->get('products', [ProductController::class, 'index'])->middleware($cache);
```

O terceiro argumento, `keyResolver`, troca a chave, por exemplo para separar por usuário. Não use cache compartilhado em respostas que dependem do usuário sem incluir o usuário na chave.

## Idempotência

`IdempotencyMiddleware` lê o cabeçalho `Idempotency-Key`. Uma repetição com a mesma chave recebe a resposta gravada em vez de executar o handler de novo, o que protege pagamentos e pedidos contra reenvio do cliente.

```php
use Nimbus\Middleware\IdempotencyMiddleware;
use Nimbus\Redis\RedisIdempotencyStore;

$router->post('payments', [PaymentController::class, 'store'])
    ->middleware(new IdempotencyMiddleware(new RedisIdempotencyStore($redis), ttlSeconds: 86_400));
```

Com `required: true` (padrão), a falta do cabeçalho responde `422`. A resposta repetida traz o cabeçalho `idempotency-replayed: true`. A mesma chave com outro método, caminho, query string, `Content-Type` ou corpo responde `409` (`Conflict`), para que um cliente não reaproveite uma chave em outra operação. A query é comparada em ordem canônica (`?a=1&b=2` e `?b=2&a=1` são a mesma requisição), e o `Content-Type` sem diferença de maiúsculas nem de espaços entre os parâmetros.

Enquanto a primeira requisição com uma chave roda, a chave fica reservada. Uma repetição que chega nesse meio-tempo (o duplo clique, o SDK que refaz) recebe `409` com `Retry-After: 1` e não executa o handler, como pede o draft da IETF `draft-ietf-httpapi-idempotency-key-header`. Depois, a repetição recebe a resposta gravada.

- A reserva é um lease de `lockSeconds` (60 por padrão): um worker que morre no meio libera a chave quando o lease vence. Use um valor maior que o tempo do handler mais lento da rota.
- Se o handler lançar exceção, a reserva é liberada e nada é gravado, então a próxima repetição executa de novo.
- Se o cliente desconectar (o timeout de um SDK, por exemplo), o PAM cancela o handler no ponto em que ele estiver, e a chave fica reservada até o lease vencer: repetições recebem `409`. Depois do lease, uma repetição executa o handler de novo, e a primeira execução pode ter parado em qualquer ponto (o gateway pode ter cobrado). Por isso, repasse a mesma `Idempotency-Key` ao provedor de pagamento: os gateways aceitam chave de idempotência, e essa é a proteção para a repetição que chega depois do lease.
- O `RedisIdempotencyStore` reserva com `SET NX EX` e libera só o próprio lease (compare-and-delete), entre todos os workers e servidores. O `MemoryIdempotencyStore` reserva só dentro do worker.
- Um store próprio que não implemente `Nimbus\Idempotency\IdempotencyLock` continua funcionando sem reserva, e o middleware registra um aviso ao ser criado: repetições concorrentes podem executar o handler de novo.

## Stores próprios

Os três middlewares recebem o store por interface. Para guardar em outro lugar, implemente:

| Interface | Métodos |
| --- | --- |
| `Nimbus\RateLimit\RateLimitStore` | `consume(string $key, int $requestsPerSecond, int $capacity, float $now): RateLimitDecision` |
| `Nimbus\Cache\ResponseCacheStore` | `get(string $key, int $now): ?CacheRecord`, `put(string $key, CacheRecord $record)`, `forget(string $key)` |
| `Nimbus\Idempotency\IdempotencyStore` | `get(string $key, int $now): ?IdempotencyRecord`, `put(string $key, IdempotencyRecord $record)` |
| `Nimbus\Idempotency\IdempotencyLock` (opcional, no mesmo store) | `acquire(string $key, int $leaseSeconds): ?string`, `release(string $key, string $token)` |

`RateLimitDecision` traz `allowed`, `limit`, `remaining` e `retryAfterSeconds`, que viram os cabeçalhos da resposta. `consume()` precisa ser atômico entre workers; um `get` seguido de `put` deixa passar requisições a mais sob concorrência. `get()` dos outros dois devolve `null` para registros vencidos (`expiresAt` menor que `$now`).
