# Servidor MCP

O pacote `pushinbr/nimbus-mcp` expõe tools, resources e prompts do app como um servidor [Model Context Protocol](https://modelcontextprotocol.io): agentes de IA e IDEs chamam a API do backend por Streamable HTTP (uma rota do Nimbus atrás da autenticação) ou por stdio (clientes locais).

É um adaptador fino sobre o SDK oficial em PHP, [`mcp/sdk`](https://github.com/modelcontextprotocol/php-sdk): o protocolo, a descoberta por atributo e os transportes são do SDK. O Nimbus entra com a rota, o container que monta os handlers, o cache que guarda as sessões e a autenticação.

## Instalação

```bash
pam composer require pushinbr/nimbus-mcp
```

Precisa de PHP 8.4 e do `pushinbr/nimbus` 0.8.21 ou mais novo. Para o comando de stdio, também do `symfony/console`.

## Configuração

```php
// app/Mcp/Catalog.php
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpTool;

final class Catalog
{
    public function __construct(private readonly Products $products)
    {
    }

    /** Preço de um produto, em centavos. */
    #[McpTool(name: 'product_price')]
    public function price(string $sku): int
    {
        return $this->products->find($sku)->price;
    }

    #[McpResource(uri: 'catalog://currency', mimeType: 'application/json')]
    public function currency(): array
    {
        return ['currency' => 'BRL'];
    }
}
```

```php
// bootstrap/app.php
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\BearerTokenAuthenticator;
use Nimbus\Mcp\McpServer;

// O mount() usa o Authenticator da API (veja Autenticação).
$app->container()->instance(Authenticator::class, new BearerTokenAuthenticator($tokens));

$mcp = new McpServer(
    'loja',
    '1.0.0',
    basePath: dirname(__DIR__),
    discover: ['app/Mcp'],
    allowedHosts: ['api.exemplo.com.br'],
);
$app->container()->instance(McpServer::class, $mcp); // para o mcp:stdio
$mcp->mount($app, '/mcp');
```

- Suba com um worker só (`pam start --workers 1`) ou com um cache compartilhado (veja [No worker do PAM](#no-worker-do-pam)): com o `MemoryStore` padrão, os outros workers respondem `404` a uma sessão que não abriram.
- `mount()` registra `GET`, `POST` e `DELETE` em `/mcp` atrás do `auth()` ([Autenticação](autenticacao.md)); sem `Authenticator` no container, o `listen()` para com `LogicException`. Sem token válido, a resposta é `401` (`application/problem+json`) antes de chegar ao SDK. Middlewares passados depois do caminho rodam antes (`$mcp->mount($app, '/mcp', true, 'throttle:60,1')`). Com `authenticated: false`, a rota é pública e precisa de um middleware `throttle`: cada `initialize` abre uma sessão que o cache guarda por `sessionTtl` (1 hora por padrão). O preflight de CORS (`OPTIONS`) não pede token.
- `allowedHosts` é obrigatório em produção: a proteção contra DNS rebinding do SDK só responde aos hosts da lista (o padrão é `localhost`, `127.0.0.1` e `[::1]`) e devolve `403` aos outros. Origens de navegador vão em `allowedOrigins`. Uma requisição com `Host` que não seja um nome ou endereço só (com porta opcional) recebe `400`. A página de mesma origem é comparada com o esquema da própria requisição: atrás de um proxy que termina o TLS, o worker vê `http`, então ponha a origem `https://` em `allowedOrigins`.
- `configure` recebe o `Builder` do SDK antes do build, para tools registradas à mão, prompts, instruções ou logger. Não troque o `setFiberContext()` nem o `setFiberScheduler()` que o pacote instala: sem eles, o handler perde o usuário da requisição ou falha ao esperar I/O.

## Stdio

```bash
pam bin/nimbus mcp:stdio
```

Serve as mesmas tools por stdin e stdout, para clientes que sobem o servidor sozinhos (Claude Desktop, IDEs):

```json
{ "mcpServers": { "loja": { "command": "pam", "args": ["bin/nimbus", "mcp:stdio"], "cwd": "/caminho/do/app" } } }
```

## Usuário e permissões

Os argumentos de uma tool vêm do cliente MCP. O usuário sai do container: o escopo da requisição (`Request`, `Principal`, `AuthContext`) é levado para o Fiber em que o SDK roda cada handler.

```php
public function __construct(private readonly \Nimbus\Container\Container $container)
{
}

#[McpTool(name: 'refund_order')]
public function refund(string $order): string
{
    $user = $this->container->get(\Nimbus\Auth\Principal::class);
    $user->can('orders.refund') || throw new \Mcp\Server\Exception\ToolCallException('Sem permissão.');
    // ...
}
```

No stdio não há requisição HTTP nem `Principal` (`$container->has(Principal::class)` é `false`): um handler que precisa de usuário confere e recusa, porque o `get()` lança exceção e o cliente recebe `Error while executing tool`.

Uma sessão MCP só atende o usuário que a abriu: outro token com o mesmo `Mcp-Session-Id` é recusado pelo SDK.

## No worker do PAM

- O servidor do SDK (registro, descoberta, handlers) é montado uma vez por worker, na primeira requisição, e reaproveitado. `$mcp->builds()` conta as montagens.
- Cada requisição HTTP tem um transporte próprio. Nada da requisição ou da sessão fica no objeto `McpServer`.
- As sessões e o resultado da descoberta ficam no `Nimbus\Cache\Repository` do container (ou em `Cache::repository()`), com o prefixo `nimbus-mcp:`. Com o `RedisCacheStore` (`pushinbr/nimbus-redis`), todos os workers e servidores compartilham as sessões. Com o `MemoryStore` padrão, cada worker tem as suas: use um worker só ou o Redis. Com vários workers e o `MemoryStore`, cada worker registra um aviso no log ao montar o servidor.
- O SDK roda cada handler num Fiber próprio. O pacote instala o agendador de Fibers do SDK, então o I/O assíncrono do PAM (Redis, banco, cliente HTTP, `Pam\Async\delay()`) espera ali sem derrubar a requisição nem travar as outras requisições do worker. A descoberta é carregada na montagem do servidor, no Fiber da requisição.

## Fora do pacote

- Servidor de autorização OAuth 2.1 para clientes MCP remotos: autentique com os tokens do Nimbus.
- Cliente MCP e SDK de LLM.
