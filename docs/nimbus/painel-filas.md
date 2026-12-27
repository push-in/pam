# Painel de filas

O pacote `pushinbr/nimbus-queue-dashboard` mostra o estado das filas duráveis do Nimbus: jobs pendentes, atrasados, em execução e falhos, jobs por minuto e tempo médio na última hora, a lista de jobs sem payload, e permite reenfileirar ou apagar jobs falhos. Também expõe gauges para o Prometheus.

Funciona com qualquer fila que implemente `Nimbus\Jobs\InspectableQueue`: `DatabaseJobQueue` (núcleo) e `RedisJobQueue` (`pushinbr/nimbus-redis`). Nada roda em segundo plano: as contagens são lidas quando a API ou o scrape pedem, toda leitura tem limite, e a vazão é gravada pelos próprios workers em lotes.

## Instalação

```bash
pam composer require pushinbr/nimbus-queue-dashboard
```

Precisa de PHP 8.4 e da versão do `pushinbr/nimbus` que traz o `Nimbus\Jobs\InspectableQueue`.

## Configuração

```php
use Nimbus\Auth\Gate;
use Nimbus\Auth\Principal;
use Nimbus\Jobs\DatabaseJobQueue;
use Nimbus\Jobs\InvokableJobHandler;
use Nimbus\Jobs\JobWorker;
use Nimbus\Middleware\StartSessionMiddleware;
use Nimbus\Middleware\VerifyCsrfTokenMiddleware;
use Nimbus\QueueDashboard\QueueDashboard;

$queue = new DatabaseJobQueue($databases, $codec, queue: 'default');

$gate = $app->container()->get(Gate::class);
$gate->define('viewQueues', static fn (Principal $user): bool => $user->identifier() === '1');
$gate->define('manageQueues', static fn (Principal $user): bool => $user->identifier() === '1');

// O store de cache guarda a vazão; use o RedisCacheStore para somar todos os workers.
$dashboard = QueueDashboard::fromApp($app, $cacheStore)->queue($queue);

// A API HTTP num prefixo próprio: sessão e CSRF primeiro, depois a autenticação.
$dashboard->mount($app, '/ops/queues', StartSessionMiddleware::class, VerifyCsrfTokenMiddleware::class);

// Vazão: envolva o handler de cada worker com o nome da fila.
$worker = new JobWorker($queue, $dashboard->recording(new InvokableJobHandler($app->container()), 'default'));

// Gauges do Prometheus:
$dashboard->metrics($metricsRegistry);
```

No `mount()`, os middlewares passados rodam primeiro e depois vem a autenticação pelo `Authenticator` do container. Com sessão por cookie, passe o middleware de sessão e o de CSRF; com token bearer, o CSRF não é necessário. O `routes(RouteRegistrar $routes)` registra os mesmos handlers num grupo montado por você.

Como segunda barreira, os endpoints de escrita recusam um pedido que o navegador enviou de outra origem, mesmo sem o middleware de CSRF: o `Sec-Fetch-Site` tem de ser `same-origin` (ou `none`) e, sem ele, o `Origin` tem de bater com o `Host` do pedido. Pedidos sem nenhum dos dois (scripts, `curl`) e pedidos com token `Bearer` passam. Outros esquemas de `Authorization` (Basic, Digest, Negotiate) não passam, porque o navegador manda essas credenciais sozinho. Sirva o painel na mesma origem da página que o chama.

## No painel de administração

Com o `pushinbr/nimbus-admin`, o painel vira a ferramenta `queues` do admin, com tela pronta (contagens, barras por minuto, jobs por estado e, com `manageQueues`, repetir ou descartar falhos), sem `mount()`:

```php
use Nimbus\Admin\Admin;

$panel = Admin::panel($app, '/admin', loginUrl: '/login');
$dashboard->admin($panel);   // GET /admin/api/tools/queues, tela em /admin/tools/queues
```

As rotas ficam atrás do login, da ability `viewAdmin` e do CSRF do painel, e a ferramenta só aparece para quem tem `viewQueues`. A tela consulta a API a cada 5 s só enquanto a aba está visível e a tela aberta. Veja [Painel de administração](./admin.md#ferramentas-tool).

## Permissões

| Habilidade | Libera |
| --- | --- |
| `viewQueues` | visão geral e listas de jobs |
| `manageQueues` | reenfileirar e apagar jobs falhos (`canManage` na visão geral) |

Cada handler confere a habilidade. Enquanto o app não definir a habilidade no `Gate` (nem tiver um `Gate::before()`), o acesso é negado para todos: um `Principal` cujo `can()` aceita tudo ou um token com escopo `*` não bastam. É o mesmo comportamento do gate do Horizon fora do ambiente local.

## API

Caminhos relativos ao ponto de montagem. As respostas vêm com `cache-control: no-store, private`. Erros vêm em `application/problem+json`: 401 sem usuário, 403 sem a habilidade ou numa escrita de outra origem, 404 para fila ou job falho que não existe, 422 para parâmetro inválido.

| Método e caminho | Corpo | Resposta |
| --- | --- | --- |
| `GET /` | | `{"queues": [...], "generatedAt": 1733150460, "canManage": true}` |
| `GET /{fila}/jobs?state=pending&limit=50` | | `{"data": [...]}` |
| `POST /{fila}/failed/{id}/retry` | | `{"retried": 1}` |
| `POST /{fila}/failed/retry` | `{"ids": ["..."]}` ou `{"all": true}` | `{"retried": N}` |
| `DELETE /{fila}/failed/{id}` | | `{"forgotten": 1}` |
| `POST /{fila}/failed/forget` | `{"ids": ["..."]}` ou `{"all": true}` | `{"forgotten": N}` |

Cada fila da visão geral:

```json
{
  "name": "default",
  "driver": "database",
  "counts": {"pending": 0, "delayed": 0, "running": 0, "failed": 0},
  "throughput": {
    "window": 3600, "processed": 0, "failed": 0, "perMinute": 0.0, "avgMs": null,
    "series": [{"t": 1733146920, "processed": 0, "failed": 0, "avgMs": null}]
  }
}
```

- `driver`: `database`, `redis` ou `other` (ou o valor passado em `queue($fila, driver: ...)`).
- `series`: 60 itens, um por minuto, do mais antigo ao mais novo; `t` é o início do minuto em segundos Unix.
- `processed` conta execuções (tentativas) concluídas; `failed` conta as que lançaram exceção ou devolveram `Retry` ou `DeadLetter`; `avgMs` é o tempo médio, `null` quando nada rodou.

Cada job da lista traz `id`, `name` (o `jobName()` do job ou `null`), `attempts`, `maxAttempts`, `availableAt`, `leaseUntil`, `failure` (classe da exceção) e `failedAt`. O `state` aceita `pending`, `delayed`, `running` ou `failed`; o `limit` vai de 1 a 200. O payload nunca é devolvido, porque pode ter dado pessoal. Em jobs falhos o nome é lido do começo do envelope do `JobCodec`, e `maxAttempts`, `availableAt` e `leaseUntil` vêm `null`.

As chamadas em lote tratam no máximo 1.000 jobs falhos: `ids` aceita de 1 a 1.000 ids, e `all` pega até os 1.000 mais recentes da fila, lidos de 100 em 100 (o job falho guarda o payload inteiro, até 64 KiB). Ids que já não estão falhos são ignorados e não entram na contagem. Com mais de 1.000 falhos, chame o `all` de novo.

## Vazão

O `QueueStats` guarda, por fila e minuto, as execuções, as falhas e o tempo total em milissegundos, em qualquer `Nimbus\Cache\Store`. Com o `RedisCacheStore` (`pushinbr/nimbus-redis`), todos os workers somam nos mesmos contadores. Com o `MemoryStore`, a API só enxerga as execuções do próprio processo, e os workers que rodam em outro processo aparecem com vazão zero.

O worker soma em memória e grava com poucos `increment()` no máximo a cada 5 segundos, na virada do minuto e quando o handler é destruído. Para gravar antes do próximo job num worker de longa duração, chame `$dashboard->stats()?->flush()`. As chaves expiram em 2 horas. Se o store falhar, o lote pendente é descartado e o job não é afetado. Ler uma fila custa um `get()` por minuto, mais dois nos minutos que tiveram execução.

## Prometheus

`metrics(MetricsRegistry $registry)` registra gauges lidos só na hora do scrape, com o rótulo `queue`:

- `nimbus_queue_pending`
- `nimbus_queue_delayed`
- `nimbus_queue_running`
- `nimbus_queue_failed`

As filas são contadas uma vez por scrape para os quatro gauges. Contadores e duração por classe de job (`nimbus_jobs_total`, `nimbus_job_duration_seconds`) ficam no `pushinbr/nimbus-otel`; a profundidade geral (`nimbus_queue_depth`) continua onde já estava.

## Por que um pacote próprio

O `laravel/horizon` depende de `illuminate/queue`, `illuminate/support` e Carbon e só funciona com Redis. Os outros monitores no Packagist são presos ao Laravel, ao CakePHP ou ao Yii2, ou são aplicações para Beanstalkd. Nenhuma biblioteca agnóstica lê o estado da fila por uma interface que a fila do Nimbus possa implementar. A lista do que foi avaliado está no README do pacote.

Veja também [Filas e agendador](filas.md).
