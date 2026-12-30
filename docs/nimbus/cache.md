# Cache da aplicação e tags

`Nimbus\Cache\Repository` guarda valores calculados (consultas, respostas de APIs externas, contadores) num `Store`. Para guardar a resposta HTTP inteira de uma rota, use o `ResponseCacheMiddleware` ([Redis](./redis.md#cache-de-resposta)).

## Stores

| Store | Onde fica | Para |
| --- | --- | --- |
| `Nimbus\Cache\MemoryStore` | memória PHP do worker, até 10 000 chaves (as mais antigas saem primeiro) | desenvolvimento, testes, cache local de um worker |
| `Nimbus\Cache\SharedTableCacheStore` | tabela compartilhada do PAM (`Pam\Shared\Table`), na memória do servidor | produção num servidor só, com `pam start --workers N` e sem Redis |
| `Nimbus\Redis\RedisCacheStore` | Redis, com prefixo `nimbus:cache:` | produção com mais de um servidor, ou cache que sobrevive ao restart |

Com o `MemoryStore`, cada worker tem o próprio cache: o `remember()` calcula o valor uma vez por worker, um `forget()` não chega aos outros workers (que continuam servindo o valor velho) e o `lock()` não protege nada entre eles. O `SharedTableCacheStore` resolve os três numa máquina; para várias máquinas, use o Redis.

```php
use Nimbus\Cache\Cache;
use Nimbus\Cache\Repository;
use Nimbus\Redis\RedisCacheStore;
use Nimbus\Redis\RedisPool;

$cache = new Repository(new RedisCacheStore(RedisPool::fromEnvironment()));

$app->container()->instance(Repository::class, $cache);
Cache::useRepository($cache);   // a fachada estática usa o mesmo repositório
```

O `MemoryStore` devolve o mesmo objeto que recebeu. O `RedisCacheStore` grava inteiros como inteiros do Redis (então `increment()` é atômico) e os outros valores com `serialize()`. Objetos só voltam como objetos para as classes listadas em `allowedClasses`; sem a lista, um objeto volta como `__PHP_Incomplete_Class`, e uma entrada gravada no Redis nunca instancia código:

```php
new RedisCacheStore($redis, prefix: 'shop:cache:', allowedClasses: [Money::class]);
```

Prefira guardar arrays e escalares.

### Cache compartilhado entre workers

O `SharedTableCacheStore` guarda o cache numa tabela compartilhada do PAM: todos os workers do mesmo `pam start` leem e gravam as mesmas entradas. A tabela fica na memória do servidor, sobrevive à reciclagem e ao reload dos workers e some quando o servidor para. Para ligar na fachada `Cache` e no `RateLimiter`, sem código:

```bash
CACHE_STORE=shared pam start index.php --workers 4
```

Ou monte o repositório no `bootstrap/app.php`:

```php
use Nimbus\Cache\Cache;
use Nimbus\Cache\Repository;
use Nimbus\Cache\SharedTableCacheStore;

$cache = new Repository(SharedTableCacheStore::orMemoryStore(rows: 8_192, valueBytes: 8_192));
$app->container()->instance(Repository::class, $cache);
Cache::useRepository($cache);
```

Fora do `pam start` (CLI, testes, PHP sem o PAM) não há tabela compartilhada: o `orMemoryStore()` e o `CACHE_STORE=shared` caem num `MemoryStore` e gravam um aviso no log. Outros valores de `CACHE_STORE` (`redis`, `file`, de um `.env` vindo do Laravel) mantêm o `MemoryStore` de antes; o Redis se liga com `useRepository()`, como acima.

| Opção | Padrão | Efeito |
| --- | --- | --- |
| `rows` | 8 192 | número de entradas da tabela (o PAM arredonda para potência de 2) |
| `valueBytes` | 8 192 | tamanho máximo do valor serializado; cada linha reserva esse tamanho |
| `allowedClasses` | `false` | classes que voltam como objeto, como no `RedisCacheStore` |

A memória é reservada por linha gravada, até `rows × valueBytes` (64 MiB com o padrão), e entra no limite `PAM_SHARED_MEMORY_MAX_BYTES` ([produção](../production.md)). Inteiros ficam numa coluna inteira, e todo `increment()` soma nela com o `incr()` atômico da tabela: incrementos concorrentes de vários workers, inclusive na criação do contador, nunca se perdem, e nenhum worker sobrescreve um contador. O store também é um `WindowCounter`: o `RateLimiter` (`hit()`, `attempt()`) conta a janela pelo mesmo caminho, com o prazo gravado por quem cria o contador e nunca estendido. Uma rajada simultânea na abertura da janela conta cada tentativa, como no Redis. Uma chave vencida, ou com um valor que não é contador, recomeça do zero sem ttl: um só worker a apaga (ganhando a disputa da geração da entrada), e os outros a leem de novo e contam no contador novo. Um valor serializado maior que `valueBytes` não é gravado nem truncado: a chave é apagada (um `get()` não devolve o valor anterior) e o log recebe um aviso por minuto. Uma entrada vencida é ignorada na leitura. Com a tabela cheia, saem primeiro as entradas vencidas e, se isso liberar menos de 1/64 das linhas, as gravadas há mais tempo, com um aviso no log: uma chave nova sempre entra. Se o aviso aparecer com o tráfego normal, aumente `rows`.

O `add()` é atômico entre workers sem ler e depois gravar: a tabela só oferece `incr()` atômico, e ganha o worker cujo incremento devolve 1. Uma chave que não existe é disputada pelo incremento que cria a linha; uma vencida, pelo incremento de uma linha de disputa com o nome da geração da entrada (um número aleatório gravado com cada valor), e quem ganha confere a geração de novo antes de gravar. Por isso o `lock()` vale entre os workers do servidor. Os limites:

- um `put()`, `forget()` ou `flush()` da mesma chave no mesmo instante de um `add()` pode deixar os dois gravarem, como em qualquer store sem transação; dois `add()` concorrentes nunca ganham juntos;
- um `add()` e um `increment()` da mesma chave nova no mesmo instante: se o `add()` já ganhou a disputa e o `increment()` contar antes de o valor do `add()` ser gravado, o valor do `add()` substitui a contagem; dois `increment()` concorrentes nunca perdem contagem;
- um worker morto (`kill -9`, OOM) entre a disputa de uma chave nova e a gravação do valor, uma janela de microssegundos, deixa a chave presa por 10 s; depois disso, o primeiro `add()` a libera.

## Ler e gravar

Injete `Repository` nos serviços:

```php
use Nimbus\Cache\Repository;

final readonly class ExchangeRates
{
    public function __construct(private Repository $cache, private RatesApi $api) {}

    public function brlPerUsd(): float
    {
        return $this->cache->remember('rates:usd-brl', 300, fn (): float => $this->api->fetch('USD', 'BRL'));
    }
}
```

| Método | Efeito |
| --- | --- |
| `get($key, $default)` | valor ou `$default` (uma closure como default só roda quando a chave falta) |
| `has($key)` | `true` quando a chave existe e não venceu |
| `put($key, $value, $ttl)` | grava; `$ttl` em segundos ou um `DateTimeInterface`; `null` grava sem prazo |
| `forever($key, $value)` | `put()` sem prazo |
| `add($key, $value, $ttl)` | grava só se a chave não existe; devolve `true` quando gravou |
| `remember($key, $ttl, $callback)` | valor guardado ou o resultado do callback, gravado pelo TTL |
| `rememberForever($key, $callback)` | `remember()` sem prazo |
| `pull($key, $default)` | lê e apaga |
| `increment($key, $by)`, `decrement($key, $by)` | contador; devolve o novo valor |
| `forget($key)` | apaga a chave |
| `flush()` | apaga todas as chaves do store (no Redis, só as do prefixo) |

`null` significa ausência: `remember()` não grava um resultado `null`, e um valor `null` gravado é lido como chave inexistente. Um TTL `0` ou negativo apaga a chave. Chaves vazias lançam `InvalidArgumentException`.

`add()` serve como trava simples entre workers, porque no Redis é um `SET NX` e no `SharedTableCacheStore` é um incremento atômico:

```php
if ($cache->add('lock:report:' . $date, 1, 60)) {
    $reports->build($date);
}
```

## Tags

`tags()` devolve uma visão do cache cujas chaves pertencem às tags. `flush()` nessa visão invalida só as chaves gravadas com aquelas tags:

```php
$cache->tags(['products'])->put('page:1', $page, 600);
$cache->tags(['products', 'user:' . $userId])->put('recommended', $items, 600);

$cache->tags('products')->get('page:1');

// Depois de alterar um produto:
$cache->tags('products')->flush();
```

Depois do `flush()` de `products`, as duas chaves acima deixam de ser lidas; chaves sem tag e chaves só com outras tags continuam.

A chave com tags é lida com o mesmo conjunto de tags com que foi gravada: `$cache->tags('products')->get('recommended')` não encontra o valor gravado com `['products', 'user:7']`. Uma chave com tag também não aparece em `$cache->get()`. `tags()` numa visão com tags acrescenta tags ao conjunto.

### Como a invalidação funciona

Cada tag tem uma versão aleatória guardada no próprio store (`tag:<nome>:version`), e a chave real é prefixada pelo hash das versões das suas tags. `flush()` troca a versão: as chaves antigas nunca mais são lidas e somem pelo TTL ou pela política de memória do Redis. Por isso `flush()` com tags não percorre chaves e custa uma escrita por tag, em qualquer store. Grave valores com tag sempre com TTL, para que as versões antigas não ocupem memória sem prazo.

## Fachada `Cache`

`Nimbus\Cache\Cache` expõe os mesmos métodos de forma estática (`get`, `has`, `put`, `forever`, `add`, `remember`, `pull`, `increment`, `forget`, `flush`, `tags`, `lock`, `restoreLock`) sobre o repositório de `Cache::useRepository()`. Sem repositório configurado, usa um `MemoryStore` do worker.

```php
use Nimbus\Cache\Cache;

Cache::tags(['users', 'user:' . $id])->put('profile:' . $id, $profile, 600);
Cache::tags(['user:' . $id])->flush();
```

Em serviços, prefira injetar `Repository`: a dependência fica visível e o teste troca o store pelo construtor.

## Locks

`lock()` dá um lock atômico com dono, como o `Cache::lock()` do Laravel. No `RedisCacheStore` é `SET NX EX` com liberação por Lua (só o dono libera), compartilhado entre workers e servidores; nos outros stores usa o `add()` do store (o `SharedTableCacheStore` vale para os workers de um servidor, o `MemoryStore` para um worker).

```php
use Nimbus\Cache\Cache;
use Nimbus\Cache\LockTimeoutException;

// roda sob o lock e libera no fim; false se outro dono tem o lock
Cache::lock('ask:' . $accountId, 30)->get(fn () => $this->ask($accountId));

// espera até 5 s pelo lock
try {
    Cache::lock('heartbeat', 10)->block(5, fn () => $this->beat());
} catch (LockTimeoutException) {
    // outro processo segurou o lock por mais de 5 s
}

// liberar em outro processo (um job)
$lock = $cache->lock('report', 120);
$lock->get();
$queue->dispatch(new BuildReport($lock->owner()));
// no job: $cache->restoreLock('report', $owner)->release();
```

`$seconds = 0` mantém o lock até `release()`. `block()` espera com `Pam\Async\delay()` dentro do PAM, sem travar as outras requisições do worker. O agendador usa o mesmo mecanismo com `CacheSchedulerLock($repository)`; o `RedisSchedulerLock` usa `RedisLock`.

## Testes

`Nimbus\Testing\TestCase` restaura a fachada no fim de cada teste (`Cache::useRepository(null)`). Num teste, use um repositório em memória:

```php
$cache = new Repository(new MemoryStore());
$this->application()->container()->instance(Repository::class, $cache);
```
