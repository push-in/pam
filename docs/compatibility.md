# Compatibilidade com Composer

Pam usa Composer sem wrappers de pacote e sem lockfile próprio. O autoloader é
descoberto a partir do entrypoint, inclusive quando `config.vendor-dir` aponta para
outro diretório.

## Contrato

| Categoria | Situação |
| --- | --- |
| Pacotes pure PHP e PSR-4 | Compatíveis pelo autoloader normal |
| `pushinbr/nimbus` | Rotas e middleware opcionais instalados pelo Composer |
| `pushinbr/pam-socket` | Eventos e rooms opcionais sobre o transporte WebSocket nativo |
| PSR-7, PSR-15 e PSR-17 | Fornecidos por `pushinbr/pam-http-psr` com as interfaces oficiais |
| PSR-3 | Consumido quando `psr/log` está instalado |
| PHPUnit e Pest | Executados dentro da Embed SAPI por `pam test` |
| Amp, Revolt e ReactPHP | Carregados e exercitados por timers/futures na suíte smoke |
| Guzzle, Monolog e OpenTelemetry | Exercitados pela suíte smoke |
| Illuminate 13 | Container, Events e Pipeline exercitados por comportamento |
| Symfony 8 | HttpFoundation + HttpKernel exercitados com dispatch real; FrameworkBundle ≥ 7.4.24 / 8.1.12 (ver [Symfony](#symfony)) |
| Slim 4 | App, routing e PSR-7 exercitados com request real |
| Extensões PHP | Compatíveis quando carregadas pela Embed SAPI |
| Bibliotecas síncronas | Funcionam, mas bloqueiam aquele worker durante a chamada |
| Código dependente de SAPI específica | Deve ser validado; `PHP_SAPI` é `embed` |

“Compatível com Composer” não significa que toda biblioteca existente possa ter
seu comportamento garantido. Pacotes podem exigir uma extensão ausente, assumir
FPM/Apache/CLI, instalar handlers globais incompatíveis com processo persistente ou
manter estado de request em singletons. Execute sempre:

```bash
pam composer install
pam doctor
pam test
```

`doctor` valida o Embed, seus INIs, o autoloader e o platform check gerado pelo
Composer dentro do próprio PAM. Se um PHP CLI existir, compara também versão/ABI,
ZTS, debug build, integer size e extensões. O CLI é diagnóstico opcional, não uma
dependência do runtime. Quando a comparação existe, diferença de extensões é
aviso explícito — ela não é escondida. Requisitos declarados pelo projeto
continuam sendo validados no próprio Embed pelo platform check do Composer.

## Aplicações persistentes

O entrypoint e objetos globais vivem por várias requisições. Evite armazenar
Request, Response, usuário autenticado, transação ou tenant em propriedades
estáticas. Pam limpa superglobais, headers, sessões e uploads, mas não pode
adivinhar estado criado pela aplicação ou por um pacote.

Para uma biblioteca bloqueante, há três estratégias:

1. usar a variante Amp/Revolt/non-blocking do pacote;
2. executar em `Pam\Task\ProcessPool`;
3. dimensionar múltiplos workers, aceitando que uma chamada ocupe um worker.

## Symfony

Toda requisição HTTP recebe `APP_RUNTIME_MODE=web=1&worker=1` no `$_SERVER`, como
no modo worker do FrankenPHP: sem a variável, o Symfony toma a SAPI `embed` por
CLI, e o FrameworkBundle renderiza os erros para terminal. Antes da 7.4.24 e da
8.1.12, essa resposta trazia a exceção inteira mesmo com debug desligado
(CVE-2026-133762). Use FrameworkBundle 7.4.24 / 8.1.12 ou mais novo.

- O valor da aplicação vence: `APP_RUNTIME_MODE` no ambiente do processo ou no
  `$_ENV` (o `.env` carregado pelo Dotenv).
- A variável fica só no `$_SERVER` da requisição, nunca no ambiente do processo:
  `pam exec`, `pam <script>` e os processos filhos continuam em modo CLI.
- O contrato executável é `compat/symfony-smoke` (FrameworkBundle 8.1, já com
  a correção) com `tests/symfony/run.py`. Ele confere o modo que o Symfony lê em
  cada requisição (`kernel.runtime_mode.web` e `.worker`) e a página de erro HTML
  de produção; sem a variável, o `web` sai `false` e o contrato reprova.

O projeto `compat/composer-smoke` é o contrato executável e possui lockfile. Antes
de ampliar a matriz, faça preflight da versão e compatibilidade e só depois altere
as dependências.

O segundo contrato, `compat/laravel-smoke`, executa Laravel 12 e 13 no host
persistente `Pam\Laravel`, valida o bridge com PHPStan nível 9 e testa isolamento
do container e estabilidade de RSS. A matriz cobre SQLite, MySQL, PostgreSQL,
Redis, fila database, Artisan, scheduler, Eloquent, auth/Sanctum, sessão/CSRF,
uploads, Flysystem, Blade, Livewire, Inertia, Scout, Reverb e gravação real de
Telescope/Pulse. Também valida injeção request-scoped em Events/Bus, locale,
serialização segura por worker, streaming progressivo, cancelamento por
desconexão, limites de resposta, downloads `Range` e `HEAD`. As classes de
integração pertencem ao binário; nenhum fork ou pacote `pam/laravel` substitui
código do framework.

### Advisories do Laravel com faixa por branch (desde 2026-12-02)

O `laravel/framework` publica um advisory por correção com a versão corrigida
de cada branch unida por `|` (`<12.76.0|<13.46.0`). O Composer lê isso como uma
faixa aberta só (`<13.46.0`), e a 12.76.0, que já traz a correção, casa com 31
advisories. Dois advisories mais antigos casam com toda versão:
GHSA-5wcm-3v2w-8362 (PKSA-4hy6-m98j-dz9f, `>=12.45.0|<13.27.0`, corrigido na
13.27.0) e GHSA-78fx-h6xr-vch4 (PKSA-8qx3-n5y5-vvnd, `<11.44.1|>=12|<12.1.1`,
corrigido na 12.1.1). Enquanto isso valer, o CI contorna assim:

- os locks commitados (`compat/laravel-smoke`) e o `packages/octane` ignoram só
  esses 2 IDs em `config.audit.ignore`, com o motivo; todo outro advisory
  reprova o `composer audit`;
- os jobs que resolvem dependências na hora (matriz do `octane.yml` e do
  `laravel-compatibility.yml`, fixture do smoke do Octane, readiness e o smoke
  da release do Octane) rodam com `COMPOSER_NO_BLOCKING=1`; sem isso, o Composer
  2.9+ recusa todo `laravel/framework ^12`;
- a matriz do `octane.yml` audita com `compat/composer-audit-resolved.py`: todo
  advisory reprova, menos os do `laravel/framework`, que passa a ter de ser a
  versão mais nova do seu major.

Tire o contorno quando o Packagist mostrar uma faixa por branch nos advisories
do Laravel (`>=12.0.0,<12.76.0|>=13.0.0,<13.46.0`): apague o `env`, o script, o
teste `tests/test_composer_audit_resolved.py` e os 2 IDs, e confira que
`composer audit` passa na 12.x e na 13.x mais novas.

## Event loops de terceiros

Amp 3 usa Revolt. Quando um Future de terceiro suspende a Fiber raiz sem um
envelope Pam, o runtime executa o loop Revolt até o Future concluir e depois
retoma o dispatch. Isso preserva o código e o autoload normais, inclusive dentro
de uma rota persistente. Não significa que Revolt virou um driver do event loop nativo: enquanto
o loop de terceiro está rodando, ele ocupa aquele worker. Para hot paths, use
`Pam\Async`, `Pam\Http\Client`, streams e operações nativas; para
compatibilidade, use o pacote Composer sem fork.

O OpenTelemetry recebe um contexto raiz explícito ao entrar na Fiber, então não
depende de liberar FFI para instalar o observer de Fiber. Se o usuário habilitar o
observer oficial do pacote, a configuração dele continua sendo respeitada.
