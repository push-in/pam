# Dashboards no Grafana

O Nimbus não tem painel próprio de métricas: ele expõe séries Prometheus, e o pacote `pushinbr/nimbus-otel` traz três dashboards prontos para o Grafana em `resources/grafana/`. Esta página mostra como ligar as métricas, subir Prometheus e Grafana e importar os dashboards.

## Ligar as métricas

```bash
pam composer require pushinbr/nimbus-otel
```

```php
use Nimbus\Cache\Repository;
use Nimbus\Telemetry\Telemetry;

$telemetry = Telemetry::fromEnvironment()->install($app);                        // requisições, workers e queries

$worker = new JobWorker($queue, $telemetry->job(new SendInvoiceHandler()));   // nimbus_jobs_total, nimbus_job_duration_seconds
$telemetry->queueDepth('default', $queue->size(...));                           // nimbus_queue_depth
$cache = new Repository($telemetry->cacheStore($redisStore, 'redis'));          // nimbus_cache_lookups_total
```

```bash
NIMBUS_METRICS=1                                           # métricas Prometheus em /metrics/app
NIMBUS_METRICS_TOKEN=um-token-com-16-ou-mais-caracteres    # sem espaços; opcional; sem ele, só rede privada ou loopback
```

Com tudo desligado, `install()` não registra nada. A segurança da rota `/metrics/app` e o `/metrics` do runtime PAM estão em [Operação em produção](./operacao.md#metricas-e-traces).

### Séries que os dashboards usam

| Série | De onde vem |
| --- | --- |
| `http_server_request_duration_seconds{http_request_method, http_route, http_response_status_code}` | toda requisição, com o template da rota |
| `nimbus_worker_resident_memory_bytes{worker}`, `nimbus_workers` | memória de cada worker e workers ativos |
| `db_client_operation_duration_seconds{db_operation_name}` | toda query do `ArcanoDatabaseProvider` do container |
| `nimbus_jobs_total{job, outcome}`, `nimbus_job_duration_seconds{job}` | handlers passados por `$telemetry->job()` |
| `nimbus_queue_depth{queue}` | filas registradas com `$telemetry->queueDepth()` |
| `nimbus_cache_lookups_total{store, result}` | leituras dos stores passados por `$telemetry->cacheStore()` |
| `nimbus_queue_pending`, `nimbus_queue_delayed`, `nimbus_queue_running`, `nimbus_queue_failed` (`{queue}`) | `QueueDashboard::metrics()` do [painel de filas](./painel-filas.md) |
| `pam_cluster_workers`, `pam_cluster_worker_info{state}` | `/metrics` do próprio PAM (`--admin-address`) |

`Nimbus\Telemetry\MetricSeries` lista as mesmas séries, e a suíte do pacote falha se um dashboard consultar uma série que nenhum código escreve.

A duração das queries segue a convenção semântica do OpenTelemetry (`db.client.operation.duration`): é a medição que o driver já faz, com os limites de bucket recomendados (1 ms a 10 s). `db_operation_name` é a primeira palavra do SQL depois de comentários e parênteses (`SELECT`, `INSERT`, `UPDATE`, ...; o que não for comando SQL conhecido vira `OTHER`). O texto da query nunca vira rótulo. Com o SDK do OpenTelemetry configurado, o mesmo histograma segue pelo OTLP como `db.client.operation.duration`, com o atributo `db.operation.name`. O listener entra na primeira requisição; a partir dela, todas as queries do worker contam, inclusive as dos jobs que ele roda.

`$name` em `cacheStore($store, $name)` vira valor de rótulo: use um nome fixo por store (`redis`, `memory`), nunca algo vindo da requisição. Leituras das versões de tag (`tag:*:version`) e dos locks não contam, e o store embrulhado mantém os próprios locks e o contador de janela atômico (rate limit).

## Docker Compose

O Prometheus faz scrape do app (`/metrics/app`) e do control plane do PAM (`/metrics`).

```yaml
# compose.yaml
services:
  app:
    image: ghcr.io/acme/orders-api:1.4.2     # a imagem do seu app
    command: ["pam", "start", "index.php", "--workers", "4", "--admin-address", "0.0.0.0:3010"]
    environment:
      NIMBUS_METRICS: "1"
      PAM_ADMIN_TOKEN_FILE: /run/secrets/pam-admin-token
    secrets: [pam-admin-token]

  prometheus:
    image: prom/prometheus:v3.17.0
    volumes:
      - ./prometheus.yml:/etc/prometheus/prometheus.yml:ro
    secrets: [pam-admin-token]

  grafana:
    image: grafana/grafana:13.4.1
    ports: ["127.0.0.1:3000:3000"]
    volumes:
      - ./grafana/datasources.yaml:/etc/grafana/provisioning/datasources/nimbus.yaml:ro
      - ./grafana/dashboards.yaml:/etc/grafana/provisioning/dashboards/nimbus.yaml:ro
      - ./vendor/pushinbr/nimbus-otel/resources/grafana:/var/lib/grafana/dashboards/nimbus:ro

secrets:
  pam-admin-token:
    file: ./pam-admin-token          # um token longo e aleatório, uma linha
```

```yaml
# prometheus.yml
global: { scrape_interval: 15s }
scrape_configs:
  - job_name: nimbus-app
    metrics_path: /metrics/app
    static_configs: [{ targets: ['app:3000'] }]
  - job_name: pam-runtime            # workers e draining
    authorization: { credentials_file: /run/secrets/pam-admin-token }
    static_configs: [{ targets: ['app:3010'] }]
```

```yaml
# grafana/datasources.yaml
apiVersion: 1
datasources:
  - { name: Prometheus, type: prometheus, uid: prometheus, url: http://prometheus:9090, isDefault: true }
```

```yaml
# grafana/dashboards.yaml
apiVersion: 1
providers:
  - name: nimbus
    folder: Nimbus
    type: file
    options: { path: /var/lib/grafana/dashboards/nimbus }
```

Se o app estiver com `NIMBUS_METRICS_TOKEN`, acrescente `authorization: { credentials: <token> }` ao job `nimbus-app`.

## Sem Docker

Os mesmos arquivos servem para os binários oficiais do Prometheus e do Grafana. Com o app e o control plane no loopback, o control plane não pede token:

```bash
NIMBUS_METRICS=1 PAM_PORT=3000 pam start index.php --workers 4 --admin-address 127.0.0.1:3010
```

```yaml
# prometheus.yml
global: { scrape_interval: 15s }
scrape_configs:
  - job_name: nimbus-app
    metrics_path: /metrics/app
    static_configs: [{ targets: ['127.0.0.1:3000'] }]
  - job_name: pam-runtime
    static_configs: [{ targets: ['127.0.0.1:3010'] }]
```

```bash
prometheus --config.file=prometheus.yml --web.listen-address=127.0.0.1:9090
# grafana.ini: [paths] provisioning = ./provisioning, com os dois YAML acima em
# provisioning/datasources/ e provisioning/dashboards/ (url do Prometheus: http://127.0.0.1:9090)
grafana server --homepath /caminho/do/grafana --config grafana.ini
```

## Kubernetes

O chart `deploy/helm/nimbus` já liga `NIMBUS_METRICS=1` e anota os pods com `prometheus.io/*`. Com o Prometheus Operator, ligue o ServiceMonitor:

```bash
helm upgrade --install orders deploy/helm/nimbus \
    --set metrics.serviceMonitor.enabled=true \
    --set metrics.serviceMonitor.labels.release=kube-prometheus-stack
```

O ServiceMonitor faz scrape de `metrics.path` (padrão `/metrics/app`) na porta `http`, a cada `metrics.serviceMonitor.interval` (30 s). As séries ganham `namespace`, `pod` e `instance`, que viram filtros dos dashboards. O `/metrics` do runtime PAM fica no control plane (`--admin-address`) e precisa de um segundo ServiceMonitor ou PodMonitor com o token de admin; sem ele, os painéis de draining e de workers do PAM ficam vazios e o resto funciona.

Para os dashboards, o sidecar do Grafana (`grafana.sidecar.dashboards.enabled` no kube-prometheus-stack) carrega ConfigMaps com o rótulo `grafana_dashboard: "1"`:

```bash
kubectl -n monitoring create configmap nimbus-dashboards \
    --from-file=vendor/pushinbr/nimbus-otel/resources/grafana/
kubectl -n monitoring label configmap nimbus-dashboards grafana_dashboard=1
```

## Importar os dashboards

| Arquivo | UID | Mostra |
| --- | --- | --- |
| `nimbus-http.json` | `nimbus-http` | taxa, razão de 5xx e latência por rota, rotas mais lentas, status, workers, RSS, draining |
| `nimbus-jobs.json` | `nimbus-jobs` | execuções por job e resultado, razão de falha, p95 por job, profundidade e estado de cada fila |
| `nimbus-cache-db.json` | `nimbus-cache-db` | razão de acerto por store, queries e p95 por operação |

- Pela interface: *Dashboards > New > Import*, envie o JSON e escolha o Prometheus. O Grafana troca `${DS_PROMETHEUS}` pelo datasource escolhido.
- Pela API: `POST /api/dashboards/import` com `{"dashboard": <o JSON>, "overwrite": true, "inputs": [{"name": "DS_PROMETHEUS", "type": "datasource", "pluginId": "prometheus", "value": "<uid do datasource>"}]}`.
- Por provisionamento (arquivo ou ConfigMap): nada é trocado; a variável `DS_PROMETHEUS` começa no Prometheus padrão e pode ser mudada no topo do dashboard.

Os UIDs são fixos, então reimportar uma versão nova substitui a anterior. Precisa do Grafana 10.4 ou mais novo; os três foram importados e conferidos com dados no Grafana 13.4.1 e no Prometheus 3.17.0.

Filtros de todos os dashboards: `job` (job do scrape), `namespace` e `instance`, lidos de `nimbus_workers`, que todo app com `NIMBUS_METRICS=1` publica. O de HTTP tem também `route` e `runtime_job` (o job do scrape do PAM); o de jobs tem `job_class` e `queue`; o de cache e banco tem `store`.

O Prometheus renomeia o rótulo `job` de `nimbus_jobs_total` e `nimbus_job_duration_seconds` para `exported_job`, porque ele colide com o `job` do scrape. Os dashboards leem `exported_job`. Não use `honor_labels: true` nesse scrape, ou o `job` do scrape some.

## O que cada painel responde

### Nimbus / HTTP (`nimbus-http`)

| Painel | Pergunta |
| --- | --- |
| Requests/s, 5xx ratio, p95 latency | O app está atendendo, falhando ou lento agora? |
| Workers, Draining workers, Max worker RSS | Quantos workers atendem, algum está drenando, quanto o maior worker ocupa? |
| Request rate by route | Que rota recebe o tráfego? |
| 5xx ratio by route | Que rota está falhando? |
| Latency p50 / p95 / p99 | A cauda da latência está se afastando da mediana? |
| p95 latency by route | Que rota ficou lenta? |
| Responses by status code | Os erros são 4xx de cliente ou 5xx do servidor? 499 indica cliente que desistiu. |
| Slowest routes (time range) | Quais as 20 rotas com maior p95 no intervalo, com taxa e 5xx de cada uma? |
| Resident memory per worker | Algum worker cresce sem parar (vazamento, `--max-requests` alto)? |
| Workers | Os workers do Nimbus batem com os do PAM? Quantos estão drenando? |

### Nimbus / Jobs and queues (`nimbus-jobs`)

| Painel | Pergunta |
| --- | --- |
| Jobs/s, Failure ratio, Queue depth, Failed jobs stored | A fila anda e quanto está falhando? |
| Runs by job and outcome | Que job roda mais, e com que resultado (`complete`, `retry`, `dead_letter`, `failed`)? |
| Failure ratio by job | Que job está falhando? |
| p95 duration by job | Que job ficou lento? |
| Queue depth | A fila acumula (consumo menor que produção)? |
| Pending / Delayed / Running / Failed by queue | Em que estado estão os jobs de cada fila? |

*Failed jobs stored* e os painéis por estado leem as séries `nimbus_queue_*` do [painel de filas](./painel-filas.md); sem ele, mostram "Needs nimbus-queue-dashboard metrics". As séries de jobs aparecem depois da primeira execução.

### Nimbus / Cache and database (`nimbus-cache-db`)

| Painel | Pergunta |
| --- | --- |
| Cache hit ratio, Cache reads/s | O cache está servindo as leituras? |
| Hit ratio by store, Reads by store and result | Qual store perde mais leituras? |
| Queries/s, Query p95 | Quanto o banco recebe e com que latência? |
| Queries by operation, p95 query duration by operation | Que tipo de query cresceu ou ficou lento? |

O SQL de uma query lenta não está nas métricas. Com traces ligados ([Operação em produção](./operacao.md#metricas-e-traces)), cada query vira um span com `db.query.text` (com placeholders, nunca valores); no Tempo, `{ span.db.operation.name = "SELECT" && duration > 100ms }` no Explore lista as mais lentas.

## Alertas

As mesmas regras de [Operação em produção](./operacao.md#metricas-e-traces), em formato de arquivo de regras do Prometheus, com duas para jobs e cache:

```yaml
groups:
  - name: nimbus
    rules:
      - alert: NimbusHighErrorRate
        expr: sum(rate(http_server_request_duration_seconds_count{http_response_status_code=~"5.."}[5m]))
            / sum(rate(http_server_request_duration_seconds_count[5m])) > 0.02
        for: 10m
      - alert: NimbusSlowRequests
        expr: histogram_quantile(0.95, sum by (le) (rate(http_server_request_duration_seconds_bucket[5m]))) > 0.5
        for: 10m
      - alert: NimbusQueueBacklog
        expr: max(nimbus_queue_depth) > 1000
        for: 15m
      - alert: NimbusJobFailures
        expr: sum by (exported_job) (rate(nimbus_jobs_total{outcome=~"failed|dead_letter"}[15m]))
            / sum by (exported_job) (rate(nimbus_jobs_total[15m])) > 0.05
        for: 15m
      - alert: NimbusCacheHitRatioLow
        expr: sum by (store) (rate(nimbus_cache_lookups_total{result="hit"}[15m]))
            / sum by (store) (rate(nimbus_cache_lookups_total[15m])) < 0.5
        for: 30m
```

Ajuste os limites ao objetivo de cada serviço. Cada alerta tem um runbook em [Operação em produção](./operacao.md#runbooks).
