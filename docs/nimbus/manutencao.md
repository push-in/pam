# Modo de manutenção

`bin/nimbus down` põe a aplicação em manutenção: toda requisição recebe `503` com `Retry-After`, menos os health checks, as métricas, os caminhos liberados e quem tem o segredo de acesso. `bin/nimbus up` volta ao normal. Os dois comandos fazem parte do núcleo (`pushinbr/nimbus` 0.8.20) e precisam do `symfony/console`, como os outros comandos do [console](./console.md). Eles não carregam o `bootstrap/app.php`.

## Ativar no app

Registre o `MaintenanceMiddleware` antes de qualquer outro middleware, para que sessão, banco e autenticação não rodem durante a manutenção:

```php
use Nimbus\Maintenance\MaintenanceMiddleware;

$app = new Nimbus\App();
$app->middleware(MaintenanceMiddleware::fromEnvironment($root)); // $root = dirname(__DIR__) no bootstrap/app.php
// depois: sessão, CSRF, autenticação...
```

Sem o middleware, `down` só grava o arquivo e nada muda nas respostas. Passe sempre a raiz do app (`$root`): o `bin/nimbus` grava o arquivo na raiz do app, e sem o argumento o middleware procura no diretório de trabalho do servidor. Com `pam start` rodado de outro diretório (um serviço do systemd sem `WorkingDirectory`, por exemplo), os dois lados olhariam para arquivos diferentes, e a manutenção não ligaria.

## Comandos

```bash
pam exec bin/nimbus down --retry=120 --secret="$(openssl rand -hex 16)" --allow=/webhooks/* --message="Volta às 10h."
pam exec bin/nimbus up
```

| Opção de `down` | Efeito |
| --- | --- |
| `--secret=<token>` | segredo para passar pela manutenção, de 16 a 255 caracteres (letras, dígitos, `.`, `_`, `~`, `-`) |
| `--retry=<segundos>` | valor do cabeçalho `Retry-After` (1 s a 7 dias) |
| `--allow=<caminho>` | caminho que continua sendo atendido; repita a opção para mais de um; `*` no fim libera o prefixo (`/webhooks/*`) |
| `--status=503` | status da resposta, de 400 a 599 |
| `--message=<texto>` | texto curto, em uma linha, no `title` da resposta |

Cada `down` substitui o estado anterior inteiro. `up` apaga o arquivo e responde `Application was not in maintenance mode.` quando não havia manutenção.

## Resposta

A resposta segue o renderizador de erros do app. Com o padrão (`application/problem+json`):

```json
{"type":"https://pamphp.com/problems/service-unavailable/","title":"Volta às 10h.","status":503,"code":14}
```

Com `Retry-After` quando `--retry` foi passado e `Cache-Control: no-store`. O código `14` é `ProblemCode::ServiceUnavailable` (veja [Erros](./erros.md)). Sem `--message`, o `title` é `Service Unavailable`.

## O que continua no ar

- `/health`, `/ready`, `/metrics` e `/metrics/*`, para o orquestrador não reiniciar os pods e o Prometheus continuar coletando. Para trocar a lista, passe o segundo argumento: `MaintenanceMiddleware::fromEnvironment($root, except: ['/health', '/ready'])`.
- Os caminhos de `--allow`.

A comparação é feita com o caminho da requisição sem a query string. Um caminho exato ignora a barra final, como o roteador (`/health/` também passa); com `*` no fim, vale o prefixo como foi escrito.
- Requisições com o segredo:
  - no cabeçalho `X-Maintenance-Bypass: <segredo>`, para scripts e testes de fumaça;
  - no navegador, abrindo `/<segredo>`: a resposta grava o cookie `nimbus_maintenance` (`HttpOnly`, `SameSite=Lax`, `Secure` em HTTPS, válido por 12 horas) e redireciona para `/`.

O cookie guarda a validade e um HMAC derivado do segredo, nunca o segredo. Um `down` com outro segredo invalida os cookies anteriores. As comparações usam `hash_equals`.

Cuidados com o segredo:

- A visita a `/<segredo>` põe o segredo no caminho da URL, e caminhos aparecem no access log do PAM e de proxies. Para scripts, prefira o cabeçalho. Use um segredo só para cada manutenção e troque-o no próximo `down`.
- `--secret` na linha de comando aparece na lista de processos enquanto o comando roda e, se digitado, no histórico do shell. Em servidor compartilhado, rode `down` de um script de deploy, com o valor vindo de uma variável de ambiente ou de um arquivo com permissão restrita.

## Arquivo de estado

O estado fica em `storage/framework/down` (JSON), na raiz do app, ou no caminho de `NIMBUS_MAINTENANCE_FILE`. O `bin/nimbus` usa sempre a raiz do app, seja qual for o diretório de onde foi chamado; o middleware usa a raiz que recebe em `fromEnvironment($root)`. Com `NIMBUS_MAINTENANCE_FILE`, use o mesmo valor no processo que roda `bin/nimbus` e nos workers; com vários servidores, aponte para um volume compartilhado ou rode o comando em cada um.

- O arquivo guarda o SHA-256 do segredo, não o segredo. Mesmo assim, quem lê o arquivo consegue montar o cookie de acesso: mantenha `storage/` fora da raiz pública. O arquivo é gravado com permissão `0644`, para que os workers o leiam mesmo rodando com outro usuário (um arquivo ilegível deixaria tudo em 503, até o `/health`). Para fechar a leitura a outros usuários locais, restrinja o diretório: `chmod 0750 storage/framework`, com o grupo do usuário do servidor.
- A gravação é atômica (arquivo temporário e `rename`), então um worker nunca lê um estado pela metade.
- Cada worker consulta o arquivo no máximo uma vez por segundo (`stat` de um único caminho) e só relê o JSON quando ele muda. Enquanto o arquivo for do segundo atual, o JSON é relido a cada consulta, porque dois `down` no mesmo segundo podem gerar arquivos com o mesmo inode, tamanho e data. Uma mudança chega a todos os workers em até 1 s, sem reload.
- Um arquivo que existe mas não é JSON válido também conta como manutenção (503 sem segredo). Para sair, rode `up`.

## Manutenção e drenagem

São coisas diferentes. A drenagem (`NIMBUS_DRAIN_FILE` ou `SIGTERM`) tira uma instância do balanceador e deixa as outras atendendo; a manutenção responde `503` em todas as instâncias, com `/ready` ainda `200`, para o balanceador não tentar outra rota. Veja [Operação em produção](./operacao.md).
