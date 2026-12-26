# Logs e observabilidade

## Logs

Dentro do PAM, `Psr\Log\LoggerInterface` resolve para o log estruturado do runtime. Injete onde precisar:

```php
use Psr\Log\LoggerInterface;

final readonly class CheckoutController
{
    public function __construct(private LoggerInterface $log) {}

    public function store(CheckoutInput $input, Response $response): Response
    {
        $this->log->info('checkout.created', ['order_id' => $order->id, 'total_in_cents' => $order->total]);
        // ...
    }
}
```

Exceções não tratadas são registradas no log com a mensagem; o cliente recebe só o problem+json genérico. Não coloque segredos nem dados pessoais no contexto do log.

Para ler os logs de um app gerenciado pelo PAM:

```bash
pam logs              # consulta ou acompanha os logs
pam monit             # saúde e capacidade dos processos
pam top               # métricas ao vivo
```

O servidor PAM também expõe métricas Prometheus, trace context W3C e traces OTLP/HTTP; veja a [documentação de observabilidade do PAM](https://github.com/push-in/pam/blob/main/docs/observability.md).

## Observadores do ciclo da requisição

Um `Nimbus\Lifecycle\RequestLifecycleObserver` recebe `starting($request)` e `finished($request, $response, $failure)` em volta de todo o pipeline. Serve para profilers, traces e diagnóstico de vazamento:

```php
use Nimbus\Lifecycle\RequestLifecycleObserver;
use Pam\Http\Request;
use Pam\Http\Response;

final class SlowRequestLog implements RequestLifecycleObserver
{
    /** @var \WeakMap<Request, float> */
    private \WeakMap $started;

    public function __construct(private LoggerInterface $log)
    {
        $this->started = new \WeakMap();
    }

    public function starting(Request $request): void
    {
        $this->started[$request] = hrtime(true) / 1e6;
    }

    public function finished(Request $request, Response $response, ?\Throwable $failure): void
    {
        $elapsed = hrtime(true) / 1e6 - ($this->started[$request] ?? 0.0);
        if ($elapsed > 500) {
            $this->log->warning('slow request', ['path' => $request->path, 'ms' => (int) $elapsed]);
        }
    }
}

$app->observe(new SlowRequestLog($logger));
```

Os observadores começam na ordem de registro e terminam na ordem inversa, antes do escopo da requisição ser destruído. Uma falha num observador vai para o log e não impede os outros nem a limpeza do container.

## Profiler

> Pacote `pushinbr/nimbus-profiler` (separado do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-profiler`. Namespaces e classes não mudaram.

`Nimbus\Profiler\MemoryProfiler` é um coletor limitado (até 500 requisições por padrão). Ligue só em desenvolvimento ou testes:

```php
use Nimbus\Profiler\MemoryProfiler;
use Nimbus\Profiler\ProfilerMode;

$profiler = new MemoryProfiler(ProfilerMode::Development);
$app->observe($profiler);

$profiler->recent(20);          // últimas requisições
$profiler->find($debugToken);   // pelo cabeçalho X-Debug-Token
```

Guarda só método, caminho, status, duração, variação de memória e classe da falha; corpos e cabeçalhos nunca são retidos. O modo padrão, `Disabled`, não emite nada.

## Painel de debug

> Pacote `pushinbr/nimbus-profiler` (separado do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-profiler`. Namespaces e classes não mudaram.

`Nimbus\Profiler\DebugPanel` mostra, da mais nova para a mais antiga, as requisições, queries, jobs, exceções, e-mails e chamadas HTTP de saída do worker, cada uma ligada à requisição em que aconteceu. Fica em `/_debug` (HTML) e `/_debug/entries` (JSON).

```php
use Nimbus\Http\Client\Http;
use Nimbus\Mail\Mailer;
use Nimbus\Profiler\DebugPanel;

$debug = DebugPanel::register($app);   // null fora de desenvolvimento

$app->gate()->define('viewDebugPanel', static fn (User $user): bool => $user->isDeveloper);

$jobs = $debug?->jobs($jobs) ?? $jobs;                                      // jobs despachados
$handler = $debug?->jobHandler($handler) ?? $handler;                       // jobs executados pelo worker
$mailer = $debug !== null ? $mailer->withTransport($debug->mailTransport($mailer->transport())) : $mailer;
$debug?->recordHttpFacade();                                                // chamadas pela fachada Http
```

Registre o painel depois do `ArcanoServiceProvider`: o `register()` liga o gravador de queries ao `ArcanoDatabaseProvider` quando ele já está no container. Para um cliente HTTP injetado, `$debug->httpTransport($transport)` devolve o transporte que grava as chamadas.

Regras de acesso:

- `register()` devolve `null` e não registra nada, a não ser que `APP_ENV` (ou `PAM_ENV`) seja `local`, `development`, `dev` ou `testing` e `APP_DEBUG` não seja `false`. O terceiro argumento, `enabled`, força ligado ou desligado.
- As rotas exigem um `Nimbus\Auth\Authenticator` no container e a habilidade `viewDebugPanel`, que fica fechada até o app defini-la ([Autorização](./autorizacao.md)).
- Os registros ficam só na memória do worker, num anel de 1 000 entradas (quarto argumento, `maximumEntries`). Cada worker tem o seu painel.
- Cabeçalhos sensíveis (`authorization`, `cookie`, `x-api-key`...) são mascarados. Nos corpos JSON e de formulário (`application/x-www-form-urlencoded`) e na query string, também são mascarados os campos com nomes como `password`, `token`, `secret`, `card` e `recovery_code(s)`, além dos nomes de `Nimbus\Database\EntityFields::SECRETS`. Outros corpos são guardados como texto, truncados. O corpo da resposta não é gravado.

`/_debug/entries` aceita `type` (`request`, `query`, `job`, `exception`, `mail`, `http`), `request` (o token da requisição) e `limit` (padrão 100). `/_debug/entries/{id}` devolve uma entrada. O prefixo muda no segundo argumento de `register()`, e as rotas do próprio painel não são gravadas.

## Métricas por requisição

`Nimbus\Middleware\ObserveRequestMiddleware` mede cada requisição e entrega um `Nimbus\Observability\RequestObservation` (método, padrão da rota, status, duração em segundos e classe da exceção) a um `RequestObserver`. Serve para alimentar Prometheus, StatsD ou um log de acesso:

```php
use Nimbus\Middleware\ObserveRequestMiddleware;
use Nimbus\Observability\RequestObservation;
use Nimbus\Observability\RequestObserver;

final readonly class AccessLog implements RequestObserver
{
    public function __construct(private LoggerInterface $log) {}

    public function record(RequestObservation $observation): void
    {
        $this->log->info('http.request', [
            'method' => $observation->method,
            'route' => $observation->route,             // padrão da rota, com {id}, não a URL com o id
            'status' => $observation->status,
            'ms' => (int) ($observation->durationSeconds * 1000),
            'exception' => $observation->exceptionClass,
        ]);
    }
}

$app->middleware(new ObserveRequestMiddleware(new AccessLog($logger), $app->container()));
```

Com o container, `route` é o padrão da rota casada, o que mantém baixa a cardinalidade das métricas; sem ele, é o caminho da requisição. Uma exceção não tratada é registrada com status `500` e continua subindo.

## Health checks

```php
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\DatabaseHealthCheck;
use Nimbus\Health\HealthEndpoints;
use Nimbus\Health\HealthRegistry;

$readiness = (new HealthRegistry())
    ->add('database', new DatabaseHealthCheck($app->container()->get(ArcanoManager::class)));

(new HealthEndpoints($readiness))->register($app);   // GET /health e GET /ready
```

`/health` (liveness) só prova que o worker responde e nunca consulta dependências. `/ready` (readiness) roda o registro: 503 quando algum check está `Unhealthy`, lança exceção, ou quando o worker está drenando (`pam_draining()` do PAM ou o arquivo `NIMBUS_DRAIN_FILE`). `Nimbus\Redis\RedisHealthCheck` manda `PING`.

`HealthState`: `Healthy = 1`, `Degraded = 2`, `Unhealthy = 3`; o estado geral é o pior entre as verificações. `HealthRegistry::run()` devolve `['state' => ..., 'checks' => [...]]` para quem quiser montar outra rota.

Uma verificação própria implementa `Nimbus\Health\HealthCheck` (`check(): HealthResult`). O `pam deploy` usa a URL de health (`--health-check-url`) para só trocar de release quando a nova responde.

## Métricas, traces e Sentry

> `Telemetry` vem do pacote `pushinbr/nimbus-otel` e `SentryReporter` do `pushinbr/nimbus-sentry` (separados do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-otel pushinbr/nimbus-sentry`.

`Nimbus\Telemetry\Telemetry::fromEnvironment()->install($app)` liga, conforme o ambiente, métricas Prometheus (`NIMBUS_METRICS=1`, rota `/metrics/app`), spans OpenTelemetry por requisição, query, job e chamada HTTP de saída (com o SDK `open-telemetry/sdk` configurado) e nada quando tudo está desligado. `Nimbus\Sentry\SentryReporter` reporta exceções ao Sentry com escopo isolado por requisição. Configuração, séries e alertas em [Operação em produção](./operacao.md#metricas-e-traces); dashboards do Grafana em [Dashboards no Grafana](./grafana.md).
