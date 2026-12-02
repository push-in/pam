# Dashboards no Grafana

O Nimbus não tem painel próprio de métricas. Ele expõe séries Prometheus e spans OpenTelemetry, e o pacote `pushinbr/nimbus-otel` traz três dashboards prontos para o Grafana em `resources/grafana/`. Esta página mostra como ligar a telemetria, subir Prometheus, Tempo e Grafana, e importar os dashboards.

## Ligar métricas e traces

```bash
pam composer require pushinbr/nimbus-otel
# traces (opcional)
pam composer require open-telemetry/sdk open-telemetry/exporter-otlp
```

```php
use Nimbus\Cache\Repository;
use Nimbus\Telemetry\Telemetry;

$telemetry = Telemetry::fromEnvironment()->install($app);

$worker = new JobWorker($queue, $telemetry->job(new SendInvoiceHandler()));   // nimbus_jobs_total, nimbus_job_duration_seconds
$telemetry->queueDepth('default', $queue->size(...));                           // nimbus_queue_depth
$cache = new Repository($telemetry->cacheStore($redisStore, 'redis'));          // nimbus_cache_lookups_total
```

```bash
# métricas Prometheus em /metrics/app
NIMBUS_METRICS=1
NIMBUS_METRICS_TOKEN=um-token-com-16-ou-mais-caracteres   # opcional; sem ele, só rede privada ou loopback

# traces OTLP
OTEL_PHP_AUTOLOAD_ENABLED=true
OTEL_SERVICE_NAME=orders-api
OTEL_EXPORTER_OTLP_ENDPOINT=http://tempo:4318     # ou o collector
OTEL_EXPORTER_OTLP_PROTOCOL=http/json
OTEL_TRACES_SAMPLER=parentbased_traceidratio
OTEL_TRACES_SAMPLER_ARG=0.1
```

Com tudo desligado, `install()` não registra nada. A lista completa de séries, a segurança da rota `/metrics/app` e o `/metrics` do runtime PAM estão em [Operação em produção](./operacao.md#metricas-e-traces).

## Docker Compose

Prometheus faz scrape do app e do control plane do PAM; o app manda spans OTLP direto para o Tempo. Um OpenTelemetry Collector no meio só é necessário se você quiser amostragem por cauda, filtros ou enviar para mais de um destino; nesse caso aponte `OTEL_EXPORTER_OTLP_ENDPOINT` para o collector e o collector para `tempo:4317`.

```yaml
# compose.yaml
services:
  app:
    image: ghcr.io/acme/orders-api:1.4.2
    environment:
      NIMBUS_METRICS: "1"
      OTEL_PHP_AUTOLOAD_ENABLED: "true"
      OTEL_SERVICE_NAME: orders-api
      OTEL_EXPORTER_OTLP_ENDPOINT: http://tempo:4318
      OTEL_EXPORTER_OTLP_PROTOCOL: http/json

  prometheus:
    image: prom/prometheus:v3.5.0
    volumes:
      - ./prometheus.yml:/etc/prometheus/prometheus.yml:ro

  tempo:
    image: grafana/tempo:2.8.2
    command: ["-config.file=/etc/tempo.yaml"]
    volumes:
      - ./tempo.yaml:/etc/tempo.yaml:ro

  grafana:
    image: grafana/grafana:12.1.0
    ports: ["127.0.0.1:3000:3000"]
    volumes:
      - ./grafana/datasources.yaml:/etc/grafana/provisioning/datasources/nimbus.yaml:ro
      - ./grafana/dashboards.yaml:/etc/grafana/provisioning/dashboards/nimbus.yaml:ro
      - ./vendor/pushinbr/nimbus-otel/resources/grafana:/var/lib/grafana/dashboards/nimbus:ro
```

```yaml
# prometheus.yml
global: { scrape_interval: 15s }
scrape_configs:
  - job_name: nimbus-app
    metrics_path: /metrics/app
    static_configs: [{ targets: ['app:3000'] }]
  - job_name: pam-runtime            # workers, draining, lag do event loop
    authorization: { credentials_file: /etc/prometheus/pam-admin-token }
    static_configs: [{ targets: ['app:3010'] }]
```

```yaml
# tempo.yaml
server: { http_listen_port: 3200 }
distributor:
  receivers:
    otlp:
      protocols:
        http: { endpoint: 0.0.0.0:4318 }
        grpc: { endpoint: 0.0.0.0:4317 }
storage:
  trace:
    backend: local
    local: { path: /var/tempo/traces }
    wal: { path: /var/tempo/wal }
```

```yaml
# grafana/datasources.yaml
apiVersion: 1
datasources:
  - { name: Prometheus, type: prometheus, uid: prometheus, url: http://prometheus:9090, isDefault: true }
  - { name: Tempo, type: tempo, uid: tempo, url: http://tempo:3200 }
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

Para traces, aponte `OTEL_EXPORTER_OTLP_ENDPOINT` (em `env` do chart) para o collector ou o distributor do Tempo no cluster.

## Importar os dashboards

| Arquivo | UID | Datasources |
| --- | --- | --- |
| `nimbus-http.json` | `nimbus-http` | Prometheus |
| `nimbus-jobs.json` | `nimbus-jobs` | Prometheus |
| `nimbus-cache-db.json` | `nimbus-cache-db` | Prometheus e Tempo |

- Pela interface: *Dashboards > New > Import*, envie o JSON e escolha o Prometheus (e o Tempo). O Grafana troca `${DS_PROMETHEUS}` e `${DS_TEMPO}` pelo datasource escolhido.
- Por provisionamento (arquivo ou ConfigMap): nada é trocado; os dashboards usam as variáveis `DS_PROMETHEUS` e `DS_TEMPO`, que começam no datasource padrão de cada tipo e podem ser mudadas no topo do dashboard.

Os UIDs são fixos, então reimportar uma versão nova substitui a anterior. Precisa do Grafana 10.4 ou mais novo.

Filtros de todos os dashboards: `job` (job do scrape), `namespace`, `instance`. O de HTTP tem também `route` e `runtime_job` (o job do scrape do PAM); o de jobs tem `job_class` e `queue`; o de cache e banco tem `store`, `service` (o `OTEL_SERVICE_NAME`) e `min_duration` para os painéis do Tempo.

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
| Pending / Delayed / Running / Failed by queue | Em que estado estão os jobs de cada fila (séries `nimbus_queue_*` do `pushinbr/nimbus-queue-dashboard`)? |

### Nimbus / Cache and database (`nimbus-cache-db`)

| Painel | Pergunta |
| --- | --- |
| Cache hit ratio, Cache reads/s | O cache está servindo as leituras? |
| Hit ratio by store, Reads by store and result | Qual store perde mais leituras? |
| Queries/s, Query p95 | Quanto o banco recebe e com que latência? |
| Queries by operation, p95 query duration by operation | Que tipo de query cresceu ou ficou lento? |
| Slow database spans | Que SQL passou de `min_duration`, e em que trace? |
| Slow HTTP spans | Que requisição passou de `min_duration`, e o que ela fez? |

As séries de cache só existem para stores passados por `$telemetry->cacheStore()`. A duração das queries vem da medição que o driver já faz; `operation` é a primeira palavra do SQL e o texto da query nunca vira rótulo. O SQL completo (com placeholders) fica só no span `db.query.text` do Tempo.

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
