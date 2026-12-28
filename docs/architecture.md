# Arquitetura do Pam

## Processo e ownership

Cada worker possui uma Zend Engine NTS e um event loop em C (epoll, com io_uring
quando disponível). A mesma thread que inicializa a Embed SAPI é a única autorizada
a chamar PHP. O event loop mantém sockets e timers; quando um evento precisa
executar código PHP, a chamada ao shim é síncrona e retorna comandos/uma resposta
serializada.

```text
master
  ├─ control plane: health + métricas (sem executar PHP)
  ├─ worker 1: event loop C + Zend + aplicação carregada + conexões atribuídas
  ├─ worker 2: event loop C + Zend + aplicação carregada + conexões atribuídas
  └─ worker N: event loop C + Zend + aplicação carregada + conexões atribuídas
```

`SO_REUSEPORT` distribui novas conexões no kernel. Uma conexão WebSocket permanece
no worker que aceitou o upgrade. Estado distribuído de broadcasts passa pelo
adapter Redis Streams ou NATS; rooms e callbacks continuam locais ao worker.
Um emit feito numa requisição HTTP (`Server::to($sala)->emit()` num controller) é
aplicado aos sockets do worker que atendeu a requisição quando a chamada ao PHP
termina; os sockets dos outros workers e nós recebem pelo adapter.
`Server::to($sala)->except($socket->id)->emit()` deixa de fora os sockets
indicados, neste worker e, pelo adapter, nos outros workers e nós. É o "para os
outros" de quem já aplicou a própria mudança. Um worker com runtime anterior
ignora a exclusão.

## Boot

1. `php_embed_init()` inicia a Zend Engine com argv real.
2. Pam procura o `composer.json` mais próximo, subindo a partir do script,
   respeita `config.vendor-dir` e carrega `vendor/autoload.php`. A busca para no
   primeiro diretório que outro usuário pode ter escrito: dono que não é o
   usuário nem o root, gravável por outros (o sticky de `/tmp` não basta) ou
   gravável por um grupo que não é o do usuário. O `composer.json`, o
   `autoload.php` e os diretórios do `vendor-dir` seguem a mesma regra. Fora
   dela, nada é pré-carregado e o script carrega o próprio autoload, como no
   `php`. Se houver um `composer.json` no caminho, o Pam diz no stderr qual
   entrada recusou e por quê (`pam: not preloading the Composer autoload of
   …`). Quem roda o `pam` pode confiar num diretório fora da regra pela
   variável de ambiente `PAM_TRUSTED_DIRS` (caminhos absolutos separados por
   `:`, ou `*`), lida só do ambiente do processo, nunca de arquivo do projeto.
   Um script de ferramenta (dentro do `vendor-dir`, ou um phar) faz o próprio
   bootstrap, como no `php`.
3. Os módulos do núcleo (async, I/O, streams, tasks, transporte WebSocket,
   observabilidade, HTTP e a ponte Laravel opcional) são avaliados.
4. O entrypoint da aplicação é executado uma vez e registra closures/configuração.
5. O event loop abre TCP/TLS e passa a despachar eventos sem reler o entrypoint.

## Requisição HTTP

Os transportes HTTP/1.1, HTTP/2 e HTTP/3/QUIC validam limites e política, leem o
body com deadline e transformam os dados em JSON + bytes para a fronteira C. O
bootstrap PHP cria uma Fiber raiz independente por requisição:

1. popula superglobais e `php://input`;
2. cria Request/Response tradicional ou PSR-7;
3. executa middleware e handler até concluir ou suspender;
4. ao suspender, captura output, sessão, superglobais e headers e devolve ao core C
   uma operação numérica versionada;
5. O event loop aguarda o recurso e retoma exatamente aquela Fiber com resultado ou erro;
6. respostas streaming atravessam uma fila limitada e só avançam o generator
   quando o transporte aceita o chunk;
7. fecha sessão, remove temporários, cancela Futures pendentes, limpa contexto e
   executa GC; periodicamente libera caches do gerenciador de memória PHP.

O core C recusa, antes de escrever a resposta de rede, headers acima do limite e valores com CR/LF; a faixa de status (100–599) é validada no `runtime/bootstrap.php`.

## Núcleo e pacotes

O binário não contém roteador de aplicação. `Pam\Http\Server` é a primitiva HTTP
de baixo nível; `pushinbr/nimbus` fornece `Nimbus\App`, rotas, middleware, error boundary e
descoberta de providers. `pushinbr/pam-socket` fornece a API de eventos/rooms sobre o
transporte WebSocket nativo. A integração PSR e o cliente de testes também vivem
em `pushinbr/pam-http-psr` e `pushinbr/pam-http-testing`.

Essa fronteira mantém boot, rede, segurança de transporte e lifecycle no núcleo,
mas permite versionar e instalar ergonomia de aplicação pelo Composer. Consulte
[Pacotes e extensões](packages.md).

## Concorrência

Fibers fornecem concorrência cooperativa entre requisições no mesmo worker. O shim
C extrai o descritor de `php_stream`; o event loop o observa por epoll para TCP, UDP, TLS e
qualquer stream pollable. Timers, DNS, arquivos, subprocessos e sinais também são
operações nativas, com deadline e cancelamento. Nenhum callback PHP roda fora da
thread proprietária da Zend Engine.

Cada suspensão carrega `kind`, deadline relativo e payload. O core C valida o
envelope antes de executar a operação. Desconexão, timeout ou queda da task aciona
um guard que lança cancelamento dentro da Fiber para que `finally`, `RequestScope`
e telemetria sejam concluídos. Um semáforo limita requisições simultaneamente em
voo e o scheduler mantém Futures separados pelo request ID.

O supervisor mantém todas as execuções PHP em voo e publica o deadline mais antigo,
portanto a conclusão de uma Fiber não mascara outra Fiber travada. Métricas por
worker são coalescidas no hot path e recebem um flush final agendado quando o
tráfego para, evitando gauges ou contadores stale no control plane.

Isso não transforma automaticamente extensões PHP arbitrárias em não bloqueantes.
APIs que fazem syscalls internamente sem expor um `php_stream` ainda ocupam o
worker. Use a API nativa Pam ou `ProcessPool` nesses casos.

O host Laravel é uma fronteira especial: managers e facades do framework são
process-globais, portanto PAM fixa um slot de execução PHP por worker, incluindo
callbacks Socket, e recusa configuração concorrente. A escala segura ocorre por
processos supervisionados. Aplicações PAM nativas mantêm a concorrência cooperativa
normal entre Fibers suspensas.

Subprocessos nativos recebem um grupo de processos dedicado. Timeout envia TERM,
aguarda uma janela curta, aplica KILL ao grupo e sempre coleta o processo pai;
stdout, stderr e stdin são limitados para não prender o worker nem deixar filhos
órfãos.

## Fronteira nativa

`native/pam.h` define ABI 1. O core C recusa iniciar se a versão compilada no shim
divergir. PHP pode consultar `Pam\Native\Api::abiVersion()` e capabilities
numéricas antes de usar uma integração opcional. Consulte [Native API](native-api.md).

## Isolamento e memória

`RequestScope` é armazenado no contexto da Fiber, oferece cleanup LIFO e é fechado
em todos os caminhos de saída. A amostragem de leak compara memória e contagem de
resources antes/depois do cleanup, força coleta cíclica na amostra e publica
métricas/alertas. O teste de RSS cria ciclos de objetos durante 10 mil requisições
após aquecimento e exige crescimento limitado.

## Lifecycle de produção

Cada worker publica por rename atômico um registro versionado com estado numérico,
deadline e snapshot de métricas. O master usa isso para readiness e para matar um
worker que permanece `Busy` além do deadline mais a tolerância. Ele repõe processos
com backoff exponencial e aplica limite de requisições por worker.

No SIGHUP o master abre uma geração nova, aguarda todos os registros de readiness e
só então sinaliza a antiga. Se boot/readiness falhar, encerra apenas a substituta.
No SIGTERM, cada servidor para de aceitar, drena conexões até o prazo e depois é
encerrado à força se necessário. O control plane roda numa thread nativa separada e
continua respondendo mesmo quando uma Zend Engine está bloqueada.
