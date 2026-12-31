# Compatibilidade com Composer

Pam usa Composer sem wrappers de pacote e sem lockfile próprio. O autoloader é
descoberto a partir do entrypoint, inclusive quando `config.vendor-dir` aponta para
outro diretório.

Ferramentas não recebem esse autoloader pré-carregado: um script cujo caminho
real fica dentro do `vendor-dir` (`pam vendor/bin/phpstan`, o alvo do proxy e os
workers que a ferramenta sobe com `PHP_BINARY`) ou um phar (extensão `.phar` ou
stub com `__HALT_COMPILER();`) faz o próprio bootstrap, como no `php`. Sem isso,
o `files` do projeto marcava o mesmo identificador da cópia prefixada que a
ferramenta traz (o react/promise do PHPStan e do Rector), e a cópia dela nunca
era carregada.

A regra do phar olha só o conteúdo: um script do app que traga o token
`__HALT_COMPILER();` (dados embutidos depois dele) também é tratado como phar e
não recebe o pré-carregamento; ele precisa fazer o próprio `require` do
`vendor/autoload.php`. O adaptador PSR-3 do runtime (`Pam\Observability\Logger`,
que o Nimbus liga a `Psr\Log\LoggerInterface`) não depende do pré-carregamento:
ele é declarado no primeiro uso, desde que o `psr/log` seja carregável nessa hora.
Por isso o `vendor/bin/phpunit` sob o `pam` monta o app com o mesmo logger do
`pam start`.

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
| Código dependente de SAPI específica | Deve ser validado; `PHP_SAPI` é `pam` nos workers do `pam start` e `embed` em scripts (`pam script.php`, `pam -r`) |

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

## `fastcgi_finish_request()`

No handler nativo (`Pam\Http\Server::createNative()`, o modo em que a aplicação
lê os superglobais e responde com `header()`, `http_response_code()` e `echo`),
`fastcgi_finish_request()` funciona como no PHP-FPM. O `Response::send()` do
Symfony e o `App` do Leaf chamam a função para que o trabalho do
`kernel.terminate` (Monolog com buffer, Mailer e Messenger em memória, profiler)
não entre no tempo de resposta.

- Todos os buffers de saída abertos pela aplicação passam pelos seus handlers e
  vão para a resposta, junto com os cabeçalhos e o status. O cliente recebe a
  resposta completa (com `content-length`, ou o fim do chunked de um stream já
  começado), em HTTP/1.1, HTTP/2 e HTTP/3. A conexão já pode servir a próxima
  requisição.
- O handler continua rodando. A saída, os cabeçalhos e os chunks depois da
  chamada são descartados, e uma exceção depois dela só vai para o log.
- A requisição continua ocupando a vaga de `maxConcurrentRequests` até o
  handler terminar, com o mesmo `requestTimeoutMs`. O corpo (`php://input`), a
  sessão e os arquivos de upload ainda não movidos continuam disponíveis até o
  fim do handler.
- Uma resposta comum sai durante a própria chamada, e o handler continua em
  seguida, sem suspender. Só o fim de um stream já começado (`flush()`,
  `writeChunk()`) é uma espera, como as do `Pam\Async`: aí uma requisição que
  já está pronta no mesmo worker pode rodar antes de o handler continuar.
  Depois da chamada, vale a regra de sempre: código bloqueante (`usleep()`, I/O
  síncrono) segura o worker, e uma espera do `Pam\Async` o libera. No PHP-FPM, a
  próxima requisição vai para outro processo; no PAM, ela pode rodar no mesmo
  worker, antes, durante as esperas ou depois do trabalho que vem após a
  chamada.
- Devolve `false` fora de uma requisição do handler nativo (no boot, em
  `Server::create()`, no PSR-15, no Laravel), numa segunda chamada e dentro de
  `Response::streamOutput()`. Nesses casos a resposta sai quando o handler
  retorna, como antes.

## Symfony

Toda requisição HTTP recebe `APP_RUNTIME_MODE=web=1&worker=1` no `$_SERVER`, como
no modo worker do FrankenPHP. Num servidor iniciado como script (`pam server.php`),
a SAPI é `embed`, que o Symfony toma por CLI: sem a variável, o FrameworkBundle
renderizaria os erros para terminal. Os workers do `pam start` têm SAPI própria,
`pam`, e por isso o `EventStreamResponse` sai evento a evento, como no FPM e no
FrankenPHP; na SAPI `embed`, o Symfony não chama `flush()` e os eventos chegam
juntos no fim. Antes da 7.4.24 e da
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

### symfony/runtime (`bin/console`, `public/index.php`)

O `vendor/autoload_runtime.php` do `symfony/runtime` começa com
`if (true === (require_once __DIR__.'/autoload.php') || ...) { return; }`: se o
autoloader do Composer já foi carregado, ele entende que outro front controller o
incluiu e não roda a aplicação.

- `pam <script>` e os workers de `pam start <script>` não pré-carregam o
  `vendor/autoload.php` quando o projeto tem `vendor/autoload_runtime.php` e os
  primeiros 8 KiB do script citam `autoload_runtime.php`. Assim
  `pam bin/console <comando>` roda o comando e sai com o status dele, e o
  `public/index.php` roda o runtime configurado (`APP_RUNTIME` ou
  `extra.runtime.class`) no worker. Os outros scripts continuam com o autoload
  pré-carregado.
- O `SymfonyRuntime` padrão escolhe o `HttpKernelRunner`, que atende a requisição
  da linha de comando e sai: o worker sai com status 0 antes de ficar pronto, e
  isso vira `PAM-E004` com a causa. Para servir HTTP, use um runtime que escute no
  worker do PAM, como o `pushinbr/pam-symfony-runtime`.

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
