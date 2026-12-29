# Runtime assíncrono

## Modelo

Uma requisição HTTP vive em uma Fiber raiz. Operações Pam suspendem essa Fiber e
entregam ao event loop C um envelope tipado. O event loop aguarda sem bloquear a Zend
Engine, então outras requisições do mesmo worker podem progredir. A retomada leva o
resultado para a mesma Fiber, preservando contexto e blocos `try/finally`.

```php
use Pam\Filesystem\File;
use Pam\Http\Client;
use Pam\Net\Dns;
use Pam\Process\Command;

$addresses = Dns::resolve('example.com', timeout: 2.0);
$config = File::read(__DIR__ . '/config.json', maxBytes: 1_048_576);
$health = (new Client(timeout: 3.0))->get('https://example.com/health');
$job = Command::run([PHP_BINARY, '-r', 'echo "ready";'], timeout: 2.0);
```

DNS (`getaddrinfo`) e arquivos usam o pool de threads do runtime, processos
recebem argv sem shell e output limitado, e sinais usam o watcher nativo. Todas as
operações respeitam o menor valor entre seu timeout e o deadline da requisição.

Os cabeçalhos do `Client` vão num array indexado pelo nome
(`['Authorization' => 'Bearer …']`). Uma lista de linhas ao estilo do curl
(`['Authorization: Bearer …']`), uma linha acrescentada com `$headers[] = '…'` ou um nome
numérico (`['123' => 'x']`) dão `InvalidArgumentException` antes da conexão.

O cliente segue até `maxRedirects` redirects (5 por padrão; `0` desliga). Quando o redirect
vai para outra origem (outro esquema, host ou porta, o que inclui o downgrade de `https` para
`http`), ele tira `Authorization`, `Proxy-Authorization`, `Cookie` e o `Host` que você passou,
sem diferenciar maiúsculas e minúsculas, como o curl ≥ 7.83 e o Guzzle ≥ 7.4.5. Na mesma
origem, eles continuam. Num 303, ou num 301/302 de um `POST`, o pedido seguinte é um `GET`
sem corpo, e saem também `Content-Type`, `Content-Length`, `Content-Encoding` e
`Transfer-Encoding`.

Com `connectTo`, o pedido conecta nos IPs que você passou, na ordem, em vez de resolver o host
da URL, como o `CURLOPT_RESOLVE` do curl. É o caso de quem validou o destino antes de mandar o
pedido (um webhook só para endereços públicos, por exemplo): o DNS não pode trocar o endereço
entre a validação e a conexão. O TLS continua verificando o certificado pelo host da URL, que
também é o SNI e o `Host`.

```php
$response = (new Client(maxRedirects: 0))->post(
    'https://hooks.example.com/in',
    $payload,
    ['Content-Type' => 'application/json'],
    connectTo: ['203.0.113.7', '2001:db8::7'],
);
```

O cliente tenta o próximo IP quando um recusa a conexão ou o TLS, ou não responde a tempo: cada
IP tem uma parte igual do prazo que resta (o último fica com todo o resto), então um endereço
fora do ar não consome o `timeout` inteiro. Um nome, um IP com porta ou uma lista vazia dão
`InvalidArgumentException` antes da conexão.

Com `connectTo`, o cliente não segue redirect para outro host: devolve a resposta 3xx como
está, igual a quando chega no `maxRedirects`. Se seguisse, o servidor que você validou poderia
mandar o pedido para um endereço que você não validou (`169.254.169.254`, `127.0.0.1`). Um
redirect para o mesmo host, mesmo em outra porta, é seguido e continua nos mesmos IPs. Para um
webhook, que não deve seguir redirect nenhum, passe também `maxRedirects: 0`.

## Streams e backpressure

```php
use Pam\Stream\Streams;

$socket = Streams::connect('tcp://127.0.0.1:9000', timeout: 2.0);
$socket->write("ping\n");
$reply = $socket->read(timeout: 2.0);
$socket->close();
```

`Readable` e `Writable` limitam cada bloco pelo `highWaterMark`. Em respostas, a
fila do runtime é limitada por `responseStreamQueueCapacity`; se o cliente estiver
lento, o envio aguarda e o generator PHP não produz chunks ilimitados.
`maxResponseBytes` limita o total e `maxResponseChunkBytes` limita cada operação;
se um stream ultrapassar o total depois de enviar headers, o transporte é encerrado
com erro para que o cliente não aceite um corpo truncado como completo.

```php
$app->get('/events', static function ($request, $response) {
    return $response->sse((static function (): Generator {
        for ($index = 1; $index <= 10; ++$index) {
            yield ['sequence' => $index];
            Pam\Async\delay(0.1);
        }
    })());
});
```

Desconexão do cliente cancela a Fiber e executa cleanup. HTTP/1.1 e HTTP/2
recebem os chunks incrementalmente.

Os cabeçalhos saem com o primeiro chunk, como no PHP-FPM no primeiro flush. O
que o handler pôs com `header()`, `setcookie()` e `http_response_code()` até
ali entra na resposta, pela mesma regra da resposta comum; depois do primeiro
chunk, `headers_sent()` dá `true`, e um `header()`, `setcookie()` ou
`http_response_code()` avisa "headers already sent" e não muda nada.

### `flush()` no handler nativo

Com `Pam\Http\Server::createNative()` (o caminho dos frameworks que leem os
superglobais e respondem com `echo` e `header()`, como o Symfony, o Leaf e o
CodeIgniter), `flush()` funciona como no PHP-FPM: o que a requisição imprimiu
até ali sai num chunk, com os cabeçalhos no primeiro, e a resposta vira chunked
no HTTP/1.1 (no HTTP/2, frames de dados) em vez de sair inteira com
`content-length`. Cada `flush()` seguinte manda outro chunk e espera o cliente
se ele estiver lento. É o que faz o `StreamedResponse` e o `EventStreamResponse`
do Symfony chegarem em partes:

```php
Pam\Http\Server::createNative(static function (): void {
    header('Content-Type: text/event-stream');
    foreach (['first', 'second'] as $event) {
        echo "data: {$event}\n\n";
        flush();
        Pam\Async\delay(0.5);
    }
})->listen(8080);
```

Como no PHP-FPM, `flush()` não esvazia os buffers do próprio app
(`ob_start()`): o que está neles sai no `ob_flush()` seguido de `flush()`, ou no
fim da requisição. Sem `flush()`, nada muda: a resposta sai inteira, com
`content-length`. Um `flush()` sem nada impresso não manda nada, e os
cabeçalhos continuam valendo. O `flush()` chamado fora da Fiber da requisição
(numa Fiber filha) não espera o cliente: o que foi impresso sai no próximo
`flush()` da requisição ou no fim dela. No `Server::create()`, que responde pelo
objeto `Response`, `flush()` continua sem efeito: use `stream()`, `sse()` ou
`streamOutput()`.

### Corpo grande sem `flush()` no handler nativo

No handler nativo, a resposta começa sozinha, como depois de um `flush()`, quando
o que a requisição imprimiu passa de 1 MiB. Isso vale para o `BinaryFileResponse`
do Symfony (um laço de `fwrite()` em `php://output`), para `readfile()`,
`fpassthru()` e para um `echo` longo. O corpo sai em chunks, e o worker guarda
no máximo cerca de 1 MiB dele por vez, mesmo com um arquivo maior que o
`memory_limit`. Cada chunk espera o cliente, se ele estiver lento. Os cabeçalhos
saem com o primeiro chunk, pela mesma regra do `flush()`.

Abaixo de 1 MiB, nada muda: a resposta sai inteira, com `content-length`, e um
`header()` depois do `echo` ainda vale. Acima disso, vale o que vale no PHP-FPM
depois do primeiro `flush()`: um `ob_end_clean()` ou `ob_clean()` no nível base
só descarta o que ainda não saiu, e um `header()` depois do primeiro chunk avisa
"headers already sent" e não muda nada. `PAM_OUTPUT_STREAM_BYTES` muda esse
tamanho, e `0` desliga o envio automático. O `readfile()` e o `fpassthru()`
mapeiam o arquivo e o escrevem de uma vez. Por isso, o worker só deixa um
arquivo local desse tamanho passar direto quando não há buffer do próprio app
(`ob_start()`) aberto. Dentro de um buffer do app, o arquivo é copiado para o
buffer, como no PHP-FPM com `output_buffering` ligado. O total continua limitado
por `maxResponseBytes` (256 MiB por padrão): um download maior precisa desse
limite mais alto.

## Cancelamento por desconexão

Quando o cliente desconecta, o runtime lança `Pam\Http\RequestCancelled` no ponto
em que a requisição espera (I/O, `Pam\Async\delay()`). Capture essa classe para
separar "o cliente saiu" de "o handler falhou"; a classe interna
`Pam\Internal\HttpRequestCancelled` a estende.

Um cleanup que volta a esperar I/O (`finally`, `catch`, destrutor: liberar um lock,
gravar a sessão, um rollback) recebe o cancelamento de novo a cada espera. O que
ele já escreveu no socket chega ao servidor e o resto falha, então trate esse
trabalho como melhor esforço: um lock com prazo, um banco que desfaz a transação
quando a conexão fecha. Depois de 64 cancelamentos, o runtime esquece a requisição
e o PHP fecha a Fiber à força.

O adaptador Laravel aplica o mesmo canal a `StreamedResponse` e
`BinaryFileResponse`, preservando downloads parciais (`Range`), `HEAD`, operações
`Pam\Async` dentro do callback e a ordem correta de `Kernel::terminate()`.

## Escopo da requisição

```php
use Pam\Runtime\RequestScope;

$scope = RequestScope::current();
$handle = $scope->manage(fopen('/tmp/app.log', 'ab'));
$scope->set('tenantId', 42);
$scope->defer(static function (): void {
    // transação, lock ou contexto externo
});
```

Cleanups executam em LIFO em sucesso, exceção, timeout e cancelamento. Não coloque
Request/Response em singletons: mantenha estado request-local no scope ou no
`FiberContext`.

## Configurações do PHP (ini)

O limite de tempo que a requisição põe com `set_time_limit()` (ou com
`ini_set('max_execution_time', ...)`) vale até o fim dela, como no PHP-FPM. Quando
a requisição termina (respondida, com erro ou cancelada pela desconexão do
cliente), ele volta ao valor que tinha no boot do worker, e o temporizador para
junto. Assim, o tempo de CPU de uma requisição não conta para as seguintes.

As outras configurações que uma requisição muda, com `ini_set()`,
`error_reporting()`, `set_include_path()` ou `ini_restore()`, ficam no worker
e valem para as requisições seguintes. É assim nos workers do FrankenPHP, do
RoadRunner e do Octane (ADR 0055). Os frameworks contam com isso: o Symfony e o
CodeIgniter montam o handler de sessão no primeiro request que usa a sessão, e
ele faz `ini_set('session.save_path', ...)` uma vez só. Se o PAM voltasse esse
valor ao do boot, cada worker passaria a gravar as sessões em outro diretório. Para um valor que só uma requisição deve ver, passe-o como argumento
(por exemplo, `number_format()` em vez de `ini_set('precision', ...)`).
Para mudar uma configuração de vez, faça isso no script de bootstrap. Isso inclui
`display_errors`, `error_reporting`, `ignore_user_abort()`, `gc_disable()` e
`bcscale()`: uma requisição que liga `display_errors` deixa o worker mostrando
erros para as seguintes. Não mude por requisição o que não deve valer para as
outras.

O mesmo vale para três estados que não são `ini`, mas que o PHP-FPM também zera
no fim de cada requisição:

- o fuso de `date_default_timezone_set()`: é esquecido, e o `date.timezone`
  volta a valer (um `ini_set('date.timezone', ...)` posterior funciona);
- o locale de `setlocale()`: todas as categorias voltam ao locale do boot do
  worker, que não é necessariamente `C` (o PHP liga `LC_CTYPE=C.UTF-8` quando
  existe);
- o encoding de `mb_internal_encoding()`, quando o mbstring está carregado;
- a ordem de detecção de `mb_detect_order()`, o encoding de regex de
  `mb_regex_encoding()`, o caractere de substituição de
  `mb_substitute_character()` e o encoding de saída de `mb_http_output()`,
  também com o mbstring carregado. Só a requisição que chamou um desses setters
  paga a restauração dele.

Se o script de bootstrap chamou uma dessas funções, o valor dele continua
valendo, como o `ini_set()` do bootstrap.

As configurações são do processo, e as requisições de um worker rodam
intercaladas em Fibers. Por isso:

- enquanto a requisição que chamou `set_time_limit()` está em andamento, o limite
  vale também para as outras requisições do worker que rodam ao mesmo tempo, e
  o temporizador conta o tempo de CPU delas;
- uma requisição que termina não desfaz o limite que outra requisição em
  andamento também mudou: quem restaura é a última das duas a terminar.

Isso inclui o fuso, o locale e os estados do mbstring acima: uma requisição que chama
`date_default_timezone_set($usuario->fuso)` e espera um I/O muda o fuso também
para as outras requisições que rodam no worker durante a espera. Para formatar
para um usuário, prefira passar o fuso ou o locale explicitamente
(`new DateTimeZone(...)`, `IntlDateFormatter`, `NumberFormatter`).

Para um limite de tempo por requisição que não dependa do tempo de CPU das
outras, use `requestTimeoutMs`. A restauração vale para as requisições HTTP;
mudanças feitas por handlers de WebSocket e por timers fora de uma requisição
continuam valendo para o worker.

## O que persiste entre requisições

O worker roda o bootstrap uma vez e atende muitas requisições no mesmo processo
PHP. Quando uma requisição termina, o PAM volta ao estado que o worker tinha na
primeira requisição o que o PHP-FPM zeraria no fim dela:

- as configurações `ini` e os estados da seção anterior (fuso, locale,
  mbstring);
- os handlers de `set_error_handler()` e `set_exception_handler()`, e o
  `error_get_last()`, que volta vazio;
- o `umask()`, o diretório de `chdir()` e as variáveis de `putenv()`, e `$_ENV`;
- a semente de `mt_srand()`/`srand()`: o próximo `mt_rand()`, `rand()`,
  `shuffle()`, `str_shuffle()` ou `array_rand()` sorteia uma semente nova, então
  uma semente fixa numa requisição não deixa as seguintes previsíveis;
- o modo de `libxml_use_internal_errors()`, a lista de erros do libxml, o
  loader de `libxml_set_external_entity_loader()` e o contexto de
  `libxml_set_streams_context()`, que o SimpleXML, o DOM, o XMLReader e o XSL
  usam para abrir documentos remotos;
- o contexto padrão de `stream_context_set_default()` (ou alterado pelo
  `stream_context_get_default()`): um `verify_peer` desligado ou um proxy não
  valem para o `file_get_contents()` da requisição seguinte;
- o callback de `header_register_callback()`. Como no FPM, ele roda uma vez por
  requisição, quando os cabeçalhos da resposta saem, e um `header()` dentro dele
  entra na resposta. No PAM, eles saem depois do handler, ou antes do primeiro
  chunk de uma resposta em stream (o primeiro `flush()` do handler nativo, por
  exemplo). O que a requisição registrou vale só para ela, mesmo enquanto ela
  espera e outras rodam; o que o bootstrap registrou roda em toda requisição;
- os esquemas de stream que o worker já tinha (os do PHP, como `phar://` e
  `http://`, e os que o bootstrap ou uma requisição anterior registrou): se a
  requisição os removeu com `stream_wrapper_unregister()` ou os trocou, o
  wrapper do worker volta, e a troca não vale para a próxima;
- os handlers de `pcntl_signal()`: cada sinal volta ao handler do boot, e um
  sinal que o PHP não tratava no boot volta à disposição do próprio worker;
- os cabeçalhos da última resposta HTTP de saída
  (`http_get_last_response_headers()`), que voltam a `null`;
- os superglobais, a sessão, os cabeçalhos, o código de status e os buffers de
  saída.

O que o script de bootstrap deixou continua valendo: as variáveis que ele pôs com
`putenv()` (o `PutenvAdapter` do Dotenv, por exemplo), o handler de erros do
framework, o `libxml_use_internal_errors(true)`. Só a requisição que chamou uma
dessas funções paga a restauração dela. O destrutor de um handler da requisição
roda quando o fim dela solta o handler; o que ele mudar nesses estados também
volta.

Uma mudança que não passa por essas funções não volta: as opções que uma
requisição põe com `stream_context_set_option()` num contexto que o bootstrap
guardou (um `stream_context_get_default()` numa propriedade estática, por
exemplo) ficam no contexto.

Persiste, por desenho, como no modo worker do FrankenPHP e no Laravel Octane: as
variáveis globais, as propriedades estáticas, as constantes de `define()`, as
classes e funções carregadas e os autoloaders. Persistem também o
`textdomain()` do gettext e as opções de `mb_regex_set_options()`, que o próprio
PHP não zera entre requisições (um processo do PHP-FPM também as mantém). Persiste
também um esquema de stream novo que uma requisição registra com
`stream_wrapper_register()`, e um filtro de `stream_filter_register()`: as
bibliotecas registram os seus uma vez por processo, na primeira vez que
precisam, atrás de uma flag estática (o `ClosureStream` do
`laravel/serializable-closure`, usado em todo `unserialize` de closure), e não
registrariam de novo. Daí em diante esse esquema é do worker, como os outros.
Os recursos de um wrapper que uma requisição trocou ou removeu ficam até o
worker sair: um stream aberto com ele continua funcionando.

### `register_shutdown_function()`

Uma função registrada **durante uma requisição** roda quando essa requisição
termina, na ordem do registro, e sai da lista, como no PHP-FPM. Vale também com
requisições simultâneas em Fibers: cada função pertence à requisição que a
registrou. Ela roda antes de o PAM restaurar o estado da requisição (vê o
diretório, o fuso e os handlers da requisição), e uma função que ela registra
roda em seguida. A resposta já foi enviada: o que a função imprime é
descartado. Uma exceção não pega vai para o log ("Unhandled shutdown function
exception"), e as funções seguintes rodam do mesmo jeito.

Uma função registrada **pelo bootstrap**, antes da primeira requisição (o
`HandleExceptions` do Laravel, o `ErrorHandler` do Symfony), continua rodando
só quando o worker sai. Antes desta regra, toda função rodava só quando o
worker saía, e a lista crescia um item por requisição que registrava uma (ADR
0050).

Esses estados são do processo, como as configurações `ini`: enquanto a
requisição que mudou um deles está em andamento, a mudança vale também para as
outras requisições do worker que rodam ao mesmo tempo em Fibers, e uma requisição
que termina não desfaz o que outra em andamento também mudou. Quem restaura é a
última das duas a terminar.

## Saída e buffers

O que o handler escreve (`echo`, templates) vira o corpo da resposta, como no
PHP-FPM:

- Um `ob_start()` aberto antes de uma operação Pam (`delay()`, `Http\Client`,
  `File::read()`...) continua no mesmo nível na volta, com o conteúdo e o
  callback. Enquanto a Fiber espera, os buffers dela saem da pilha de saída, e
  outra requisição do worker não os vê nem os fecha.
- Fechar todos os buffers até o nível 0 (`Response::send()` do Symfony e do
  Leaf fora da SAPI `cli`) manda a saída para o corpo, não para o log do worker.
  `ob_end_clean()` até o nível 0 descarta o que foi escrito antes, como no FPM.
  A requisição seguinte do worker não herda esse estado: `ini_set()` de
  `zlib.output_compression` continua funcionando.
- Buffers que o handler deixa abertos ao retornar são descarregados no corpo,
  passando pelos callbacks, como no fim de uma requisição do FPM. Se o handler
  lança exceção, a resposta é o erro, e o que estava nos buffers é descartado.

Isso vale no servidor HTTP do `pam` (`pam app.php`, `pam start`). Escrever direto em
`STDOUT` (`fwrite(STDOUT, ...)`) continua indo para o log do worker.

## Amp e Revolt

Futures Amp/Revolt são aceitos por `Pam\Async\await()`. A ponte executa o driver
Revolt fornecido pelo pacote para preservar compatibilidade, mas não o converte em
event loop nativo. Use a ponte para bibliotecas Composer e as APIs nativas acima no caminho de
maior concorrência.
