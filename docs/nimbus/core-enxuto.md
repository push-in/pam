# Núcleo enxuto (Nimbus 0.8)

No Nimbus 0.8 o pacote `pushinbr/nimbus` ficou só com a base do framework e os pontos de extensão. As integrações opcionais saíram para pacotes próprios, com os mesmos namespaces e nomes de classe. Um app adiciona com `pam composer require` os pacotes que usa, ou `pushinbr/nimbus-full` para ter tudo o que o 0.7 tinha.

## O que ficou no núcleo

HTTP, rotas, container, configuração, validação, autenticação (tokens, JWT, sessão, reset de senha, verificação de e-mail) e autorização, integração com o Arcano, cache (memória, banco), filas e agendador (memória, banco), eventos, e-mail, notificações por e-mail e banco, cliente HTTP, sessões, storage, tradução, health checks, métricas Prometheus, rate limit, idempotência, console e testes.

## O que saiu

| Pacote | Código | Arquivos |
| --- | --- | ---: |
| `pushinbr/nimbus-admin` | `Nimbus\Admin`, `resources/admin` | 8 + templates |
| `pushinbr/nimbus-broadcasting` | `Nimbus\Broadcasting`, `Testing\Broadcast`, `Testing\FakesBroadcasts` | 16 |
| `pushinbr/nimbus-notifications-push` | `Nimbus\Notifications\Push` (APNs, FCM) | 9 |
| `pushinbr/nimbus-notifications-webhook` | `Nimbus\Notifications\Webhook` | 3 |
| `pushinbr/nimbus-openapi` | `Nimbus\OpenApi`, `/docs` | 7 |
| `pushinbr/nimbus-otel` | `Nimbus\Telemetry` | 7 |
| `pushinbr/nimbus-profiler` | `Nimbus\Profiler` | 13 |
| `pushinbr/nimbus-redis` | `Nimbus\Redis`, `Jobs\RedisJobQueue`, `Scheduling\RedisSchedulerLock` | 15 |
| `pushinbr/nimbus-sentry` | `Nimbus\Sentry` | 2 |
| `pushinbr/nimbus-socialite` | `Nimbus\Auth\OAuth`, `Redis\RedisOAuthStateStore` | 8 |
| `pushinbr/nimbus-tenancy` | `Nimbus\Tenancy`, `ResolveTenantMiddleware`, `ArcanoTenantScope`, `ArcanoTenantMapper` | 7 |
| `pushinbr/nimbus-view` | `Nimbus\View`, `view()`, `bin/nimbus-views` | 15 |
| `pushinbr/nimbus-full` | metapacote: núcleo + todos os acima | 0 |

Pacotes novos do 0.8.1, que não saíram do núcleo e usam os ganchos abaixo: `pushinbr/nimbus-permission` ([Papéis e permissões](./permissoes.md)), `pushinbr/nimbus-2fa` ([Dois fatores e passkeys](./dois-fatores.md)) e `pushinbr/nimbus-audit` ([Auditoria](./auditoria.md)).

Pacote novo do 0.8.2: `pushinbr/nimbus-queue-dashboard` ([Painel de filas](./painel-filas.md)), sobre o gancho `Jobs\InspectableQueue`. No 0.8.2 o núcleo ganhou o [modo manutenção](./manutencao.md) (`down`/`up`), pequeno e usado por todo app em produção.

As notificações ficaram divididas: o núcleo mantém `Notifier`, a fila de envio e os canais `mail` e `database`, que não puxam dependência; os canais `push` e `webhook` saíram porque trazem provedores, assinatura de tokens e transporte HTTP/2 que a maioria dos apps não usa.

## Pontos de extensão do núcleo

O núcleo não referencia nenhuma classe dos pacotes. Onde havia acoplamento, entrou um gancho genérico:

| Gancho | Usado por | Para que mais serve |
| --- | --- | --- |
| `Events\EventHook` + `Events\EventHooks` (rodam depois dos listeners de todo evento despachado) | broadcasting (`BroadcastEventHook`) | auditoria, horizon, pulse |
| `Auth\AuthRouteExtension` (rotas sob `AuthRoutes`, com o throttle das rotas de conta; `$social` em `/oauth`, `extensions:` no caminho da conta desde o 0.8.1) | socialite (`SocialLogin`), 2fa (`TwoFactorRoutes`) | outros fatores de login |
| `App::aliasMiddleware()` e `Routing\MiddlewareAliases` (0.8.1: middleware escrito como `nome:a,b`) | permission (`role:`, `permission:`, `role_or_permission:`) | qualquer middleware com argumentos |
| `ArcanoManager::observe()` com `Database\EntityObserver` e `EntityChange` (0.8.1: entidades criadas, alteradas e apagadas pelo `entityManager()`) | audit (`AuditObserver`) | cache por entidade, busca, webhooks de dados |
| `Metrics\DurationRecorder` (segundo destino das durações do `RequestMetrics`) | otel (`OtelHistogramRecorder`) | pulse |
| `ArcanoManager::scopeRole()` e `ArcanoManager::container()` | tenancy (`ArcanoTenancy::protect()`) | soft delete, regras por linha |
| `App::router()` (leitura da tabela de rotas) | openapi (`OpenApiGenerator::forApp()`) | admin, listagem de rotas |
| `Jobs\InspectableQueue` (0.8.2: contagens e listagem de uma fila durável; `DatabaseJobQueue` e `RedisJobQueue` implementam) | queue-dashboard (`QueueDashboard`) | métricas de fila, autoscaling |
| `Notification::notRenderable()` público | canais push e webhook | canais de outros pacotes |
| `extra.pam.providers` no `composer.json` (descoberta que já existia em `PackageDiscovery`) | broadcasting (`BroadcastingServiceProvider`) | todo pacote com service provider |

## Verificação de fronteira na CI

- **Núcleo sozinho**: o job `Required PAM HTTP` instala `packages/nimbus` com o próprio `composer.lock`, sem nenhum pacote `nimbus-*`, e roda `composer verify` (PHPStan nível 9, compatibilidade da API pública, documentação, benchmark do roteador e os 366 testes).
- **Referências**: `scripts/nimbus-boundary-check.php` lê `src/` e `bin/` de todos os pacotes Nimbus com o tokenizer do PHP e falha se o núcleo referenciar uma classe, interface, trait, enum ou função de um pacote, ou se um pacote referenciar outro que não está no seu `require` ou `suggest`. Roda no mesmo job.
- **Cada pacote**: o workflow `PHP packages` testa cada `nimbus-*` contra o núcleo do mesmo commit (repositório path do monorepo), com PHPStan no nível máximo e `composer audit`. Localmente: `scripts/nimbus-package-test.sh nimbus-redis`.

## Peso antes e depois

Medido no notebook de desenvolvimento (Intel Core Ultra 9 185H, PHP 8.4.24 CLI, sem OPcache salvo onde indicado), com `pushinbr/nimbus` instalado com `composer install --no-dev` numa cópia isolada do pacote, antes (0.7.0, `main` em f0512c8) e depois (0.8.0). O boot é o de `packages/nimbus/benchmarks/boot.php`: processo PHP novo, autoloader, `new App(discoverPackages: false)`, 20 rotas e `boot()`; mediana de 40 processos.

| Medida | 0.7.0 | 0.8.0 | Diferença |
| --- | ---: | ---: | ---: |
| Arquivos PHP em `src/` | 430 | 331 | −99 (−23%) |
| Linhas em `src/` | 33.691 | 24.789 | −8.902 (−26%) |
| Bytes em `src/` | 1.364.263 | 991.728 | −27% |
| Símbolos públicos (`api-surface.json`) | 374 | 294 | −80 |
| Classes no classmap otimizado (`dump-autoload -o`) | 440 | 341 | −99 |
| OPcache para compilar todo o `src/` (`boot.php --opcache`) | 5,41 MB | 3,93 MB | −1,47 MB (−27%) |
| Memória por worker após o boot, autoload PSR-4 | 757.680 B | 749.760 B | −7,9 KB |
| Memória por worker após o boot, classmap otimizado | 851.368 B | 826.592 B | −24,8 KB |
| Tempo de boot (mediana) | 1,68–1,88 ms | 1,70–2,09 ms | dentro do ruído |
| Arquivos incluídos no boot | 21 | 21 | 0 |
| Dependências de desenvolvimento no `composer.lock` | — | −11 pacotes | Pusher, Sentry, OpenTelemetry SDK, OAuth2 client e as dependências deles |

Leitura dos números:

- O autoload do Composer é preguiçoso: um worker só carrega as classes que usa, então o boot e a memória de um app que não usava as integrações quase não mudam (21 arquivos incluídos nos dois casos). A diferença de memória vem do mapa de classes que o autoloader mantém.
- O ganho aparece onde o pacote inteiro é carregado: preload de OPcache, classmap otimizado, análise estática e instalação. Um app que usa só o núcleo compila 27% menos código e baixa menos.
- Um app que instala `pushinbr/nimbus-full` volta ao peso do 0.7, mais as dependências que já escolhia instalar.

Para repetir:

```bash
cd packages/nimbus
composer install --no-dev
php benchmarks/boot.php --samples=40
php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 benchmarks/boot.php --opcache
```

## Versões

O núcleo vai para 0.8.0 (quebra de compatibilidade permitida na linha 0.x). Os pacotes novos começam em 0.8.0, alinhados ao minor do núcleo para o qual foram feitos; a política está em [`packages/nimbus/docs/VERSIONING.md`](../../packages/nimbus/docs/VERSIONING.md#packages). A migração está em [`packages/nimbus/UPGRADE.md`](../../packages/nimbus/UPGRADE.md) e o `pushinbr/nimbus-rector` 0.2 traz `vendor/bin/nimbus-packages`, que lista e adiciona os pacotes que o código usa, e o set `NimbusSetList::NIMBUS_08`, que reescreve as quatro chamadas que mudaram.
