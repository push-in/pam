# Painel administrativo

> Pacote `pushinbr/nimbus-admin` (separado do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-admin`. Namespaces e classes não mudaram.

`Nimbus\Admin` cria um painel de listagem, criação, edição e exclusão para entidades do Arcano. É opcional: só existe no app que chama `Admin::panel()`.

Desde a 0.8.8 o painel é uma aplicação Vue 3 que vem compilada dentro do pacote (`resources/dist`) e conversa com uma API JSON em `{prefixo}/api`. O próprio pacote serve os arquivos no prefixo configurado; o app não precisa de Node, npm nem build. Até a 0.8.7 as telas eram templates `.nim.php` renderizados no servidor.

## Requisitos

- `SessionServiceProvider` (sessão e CSRF).
- Um `Auth\Authenticator` no container, normalmente o `SessionAuthenticator` da tela de login do app.
- `ArcanoServiceProvider`, para os recursos (entidades e schema compilado). Um painel só com ferramentas (`tool()`) não precisa dele.

## Registrar

```php
use App\Admin\ProductAdmin;
use App\Models\Category;
use App\Models\User;
use Nimbus\Admin\Admin;

Admin::panel($app, '/admin', loginUrl: '/login', title: 'Loja')
    ->locale('pt_BR')
    ->resource(ProductAdmin::class)  // subclasse de AdminResource
    ->resource(Category::class);     // ou só a entidade, com os padrões

$app->gate()->define('viewAdmin', static fn (User $user): bool => $user->isAdmin);
```

Rotas criadas sob o prefixo:

| Método | Caminho | O que faz |
| --- | --- | --- |
| GET | `/admin` e qualquer caminho fora de `/admin/api` e `/admin/assets` | devolve o `index.html` do app Vue; as telas são rotas do navegador (`/admin/resources/products`, `/admin/tools/queues`) |
| GET | `/admin/assets/{arquivo}` | arquivos do build, com hash no nome |
| GET | `/admin/api/meta` | descrição do painel para o usuário logado |
| GET, POST | `/admin/api/resources/{recurso}` | lista e criação |
| GET, PUT, PATCH, DELETE | `/admin/api/resources/{recurso}/{id}` | um registro, edição (PATCH grava só os campos enviados) e exclusão |
| POST | `/admin/api/resources/{recurso}/{id}/update` | edição com arquivo (o mesmo que o PUT, em multipart) |
| POST | `/admin/api/resources/{recurso}/bulk` | ação em massa |
| GET | `/admin/api/resources/{recurso}/options/{campo}` | opções de um campo `belongsTo` ou `select` |
| qualquer | `/admin/api/tools/{nome}/...` | rotas de cada ferramenta registrada com `tool()` |

Visitante sem login recebe 401 JSON na API; nas telas vai para `loginUrl?redirect=/admin/...` (sem `loginUrl`, 401). O slug do recurso vem do nome da classe no plural (`BlogPost` vira `blog-posts`).

## API

### `GET /admin/api/meta`

```json
{
  "title": "Loja",
  "locale": "pt-BR",
  "messages": {"save": "Salvar", "delete": "Excluir", "...": "..."},
  "csrf": {"header": "X-CSRF-TOKEN", "token": "kQ3..."},
  "user": {"name": "ada@example.com"},
  "resources": [{
    "slug": "products", "label": "Products", "singular": "Product", "primaryKey": "id",
    "perPage": 25, "searchable": true, "defaultSort": {"field": "id", "dir": "desc"},
    "fields": [{
      "name": "category", "label": "Category", "type": "belongsTo", "required": true,
      "nullable": false, "readonly": false, "maxLength": null, "help": "",
      "options": null, "relation": {"resource": "categories"},
      "list": true, "form": true, "sortable": false, "filterable": true, "file": null
    }],
    "actions": [{"name": "archive", "label": "Arquivar", "confirm": false}],
    "can": {"create": true, "update": true, "delete": true}
  }],
  "tools": [{"name": "queues", "label": "Filas", "endpoint": "/admin/api/tools/queues"}]
}
```

- `messages`: o conjunto `en` ou `pt_BR` mais o que o app passou em `messages()`. O app Vue não traz textos próprios; tudo vem daqui.
- `resources`: só os que o usuário pode listar (`viewAny`). `options` vem preenchido em campos `select` (`[{value, label}]`); `relation.resource` é o slug do recurso registrado para a entidade alvo, ou `null`.
- `can.update` e `can.delete` dizem se algum registro pode ter a ability; quando a policy decide por registro, a decisão final vem em cada item da lista.
- `tools`: só as ferramentas cuja ability o usuário tem.
- `file`: em campos `file` e `image`, `{"accept": ["image/png", ...], "maxBytes": 10485760}` (`accept` vazio aceita qualquer tipo); `null` nos outros.

### Lista e registro

`GET /admin/api/resources/products?page=1&perPage=25&q=caneca&sort=name&dir=asc&filter[category]=3`

```json
{
  "data": [{
    "id": "12",
    "title": "Caneca 350 ml",
    "values": {"id": 12, "name": "Caneca 350 ml", "price": 3490, "active": true, "category": "3", "created_at": "2026-11-24T08:30:00"},
    "display": {"id": "12", "name": "Caneca 350 ml", "price": "3490", "active": "Sim", "category": "Cozinha", "created_at": "2026-11-24 08:30"},
    "can": {"update": true, "delete": true}
  }],
  "meta": {"total": 1, "page": 1, "perPage": 25, "lastPage": 1}
}
```

- `values` são os valores crus que o formulário edita: id do registro relacionado em `belongsTo`, `Y-m-d`, `Y-m-d\TH:i` ou `H:i` em datas (com `:s` quando há segundos), o `value` do enum em `select`. Campos `password` nunca saem, nem em `values`, nem em `display`.
- `display` é o texto da célula na lista (o mesmo do `format()` do campo).
- `perPage` vai até 100; `sort` só aceita campos ordenáveis da lista; `filter` só campos `filterable` (`1`/`0` em booleanos). Num `belongsTo`, um id que o campo não ofereceria (registro apagado, inexistente ou fora do `query()` do recurso alvo) não acha nenhuma linha.
- Num recurso com campo `file` ou `image`, cada item traz também `files`: `{"photo": {"url": "/files/download?...&signature=...", "name": "3f9c….png"}}`, o link de cada arquivo que a linha mostra (veja [Arquivos e imagens](#arquivos-e-imagens-file-e-image)). Em `values` o campo traz o caminho no disco.
- `GET /admin/api/resources/products/12` devolve `{"data": {...}}` com o mesmo item.

### Gravar

`POST /admin/api/resources/products` e `PUT|PATCH /admin/api/resources/products/12` recebem JSON com os campos do formulário e respondem `201`/`200` com `{"data": {...}}`. A chave primária e os campos `readonly` nunca são gravados. Com dado inválido a resposta é a mesma de qualquer `ValidationException` do Nimbus:

```http
HTTP/1.1 422 Unprocessable Content
Content-Type: application/problem+json; charset=utf-8

{"status": 422, "detail": "The submitted data is invalid.",
 "errors": {"name": ["O campo Name é obrigatório."], "category": ["O campo Category é inválido."]}}
```

Um save que o banco recusa (índice único, chave estrangeira, `NOT NULL`, `CHECK`) também é 422, com a mensagem `conflict` em `errors._`, que vale para o registro e não para um campo. O app Vue mostra essa mensagem no aviso do formulário. O corpo não traz SQL, nome de tabela, de constraint nem valor. O log grava um `warning` com a mensagem do driver.

(Os demais campos do problem+json, como `type`, `title` e `code`, seguem o renderizador de erros do app.)

Com um arquivo, o corpo é `multipart/form-data` (o app Vue manda assim quando o usuário escolhe um arquivo): os campos de texto como partes de texto (`1`/`0` em booleanos, vazio para nulo) e o arquivo na parte com o nome do campo. Na edição, o app Vue manda esse corpo em `POST .../{id}/update`, que grava como o `PUT`: o PAM lê um multipart em POST em stream e aplica os limites de upload por arquivo, enquanto um corpo de `PUT` ou `PATCH` fica inteiro na memória e, acima do limite de corpo do listener (2 MiB por padrão), recebe 413 do servidor antes de chegar ao app.

`DELETE` responde 204. `POST .../bulk` recebe `{"action": "delete", "ids": ["3", "7"]}` (até 1.000 ids) e responde `{"message": "2 registros excluídos.", "count": 2}`; sem ids, 422.

`GET .../options/category?q=coz` devolve `{"data": [{"value": "3", "label": "Cozinha"}]}`, no máximo 500, filtrando pelos campos `searchable` da lista do recurso alvo e pelo nome, título, label, e-mail ou slug que o rótulo mostra (só a coluna que o rótulo mostra; se o recurso alvo reescreve `title()`, só os campos da lista). Com `&record=12`, de um registro que o usuário pode editar, a lista também traz o registro para o qual ele já aponta (veja [Autorização](#autorizacao)).

Toda escrita (POST, PUT, PATCH, DELETE) exige o token CSRF da sessão no header `X-CSRF-TOKEN` (o app Vue pega em `meta.csrf`); sem ele a resposta é 419.

## Campos a partir do Arcano

O painel lê o schema compilado e os atributos `#[Column]` da entidade:

| Coluna | Campo |
| --- | --- |
| `primary`, `bigPrimary` | `id` (só na lista) |
| `string(n)`, `char` | `text` com `maxLength` n; `email`/`url` pelo nome da propriedade |
| `text`, `longText` | `textarea` |
| `integer`, `bigInteger` | `number` |
| `float`, `decimal(p,s)` | `decimal` |
| `boolean` | `boolean` (interruptor) |
| `date`, `datetime`, `time` | seletores de data e hora |
| `enum(a,b)` ou propriedade `BackedEnum` | `select` |
| `json` | `json` (texto validado; a API também aceita objeto ou lista) |
| `#[BelongsTo]` | `belongsTo` (select com os registros do alvo, via `options/{campo}`) |
| `#[HasMany]` | nenhum por padrão; mostre os filhos no detalhe com `AdminField::hasMany()` ([Filhos de uma relação](#filhos-de-uma-relacao-hasmany)) |

Coluna `nullable` aceita vazio; coluna sem `default` e não nula é obrigatória. Uma coluna não nula com `default` (`#[Column(type: 'integer', default: 0)]`) é opcional: deixada em branco, grava o valor padrão da propriedade ou, se a propriedade não tiver um, o `default` da coluna, ao criar e ao editar. Num campo `datetime`, `date` ou `time`, o `default` com a hora da inserção (`default: AbstractColumn::DATETIME_NOW`, o `CURRENT_TIMESTAMP` do Arcano) grava a hora atual, no fuso do campo. O valor padrão da propriedade não passa pelas regras do campo: com `#[Min(1)] public int $priority = 0`, o campo em branco grava 0. Um `boolean` segue a regra de checkbox: enviado sem a chave, grava `false`, mesmo com `default: true` na coluna (a tela sempre manda o valor). Os atributos de validação do Nimbus na entidade (`#[Max]`, `#[Min]`, `#[Email]`, `#[In]`...) viram regras do campo.

**Credenciais nunca aparecem no painel.** Um campo cuja propriedade ou coluna está em `Nimbus\Database\EntityFields::SECRETS` (`password`, `password_hash`, `remember_token`, `api_token`, `token_hash`, `secret`, `two_factor_secret`, `two_factor_recovery_codes`, `totp_secret` e `recovery_codes`, em qualquer grafia: `apiToken`, `api_token`) fica fora da lista, da busca, dos filtros, da ordenação e do formulário, qualquer que seja o tipo da coluna. O painel nunca grava esse campo, nem quando o `fields()` do recurso tenta mostrá-lo. Para trocar um segredo pelo painel, use uma ação (`actions()`) que gere o valor novo. Outras propriedades ou colunas com nome de segredo também ficam fora por padrão, qualquer que seja o tipo da coluna, mas o recurso pode mostrá-las. É o nome que contém um trecho de `EntityFields::SECRET_NAME_PARTS` (`password`, `secret`, `token`, `apikey`, `credential`, `session`…), em minúsculas e sem `_` nem `-`: `passwordConfirmation`, um `password_history` `text` ou `json`, `accessToken`, `client_secret`, `webhook_secret`, `api_key`, `smtpPassword`. A regra é a mesma do log de auditoria (`EntityFields::isSecretName()`). Só os de número, booleano, data ou hora (`passwordChangedAt`, `tokenExpiresAt`, `tokenCount`) aparecem normalmente, menos o número com nome de código (`otp_code`, `pin`, `verification_code`; `EntityFields::isSecretCodeName()`), que é o próprio código e também fica oculto. Até a nimbus-admin 0.8.4, só os nomes que começam com `password` eram escondidos.

Esses campos guardam o widget da coluna: textarea para `text`, editor JSON para `json` e select para `enum` ou `BackedEnum`. Só uma coluna `string` vira campo de senha. Para mostrar um deles de novo, chame `onForm()` (e `onList()`, se quiser na lista) no `fields()` do recurso:

```php
public function fields(array $fields): array
{
    $fields['passwordHistory']->onForm();   // textarea com o valor atual
    $fields['passwordHint']->onForm();      // campo de senha, sempre vazio
    return $fields;
}
```

O formulário traz o valor atual, e salvar sem mexer nele não muda a coluna. Um campo de senha nunca sai da API (nem em `values`, nem em `display`), então vem vazio no formulário: deixado em branco ou fora do JSON na edição, ele mantém o valor gravado; preenchido, grava o novo.

Num campo `json`, o JSON digitado é gravado se a propriedade puder recebê-lo. Uma propriedade `array` recebe o JSON decodificado. Uma propriedade `string` (coluna `json` sem typecast) recebe o texto como foi digitado, então `"dark"` e `null` continuam JSON na coluna, e salvar sem mexer não muda nada. Texto que não é JSON, ou um JSON que a propriedade não aceita (uma string numa propriedade `array`), dá erro de validação no campo, e nada é gravado.

### Datas, horas e fuso

Os valores de data da API não levam fuso (`2026-12-01T10:00`), então o painel usa o mesmo fuso para mostrar o valor e para ler o que chega:

- **`datetime`** é um instante. `values` e `display` trazem o valor no fuso do app (`date_default_timezone_get()`, que vem do `date.timezone` ou de `date_default_timezone_set()`), e a gravação lê o que chega nesse fuso (`Y-m-d\TH:i`, `Y-m-d\TH:i:s` ou `Y-m-d H:i:s`). O Arcano converte e grava no fuso da conexão ([`DB_TIMEZONE`](./banco.md#conexao), UTC por padrão).
- **`date` e `time`** são valores de calendário. Ficam no fuso da conexão, o mesmo em que o Arcano lê e grava, então o dia gravado não depende do fuso do app.
- **Segundos:** `values` traz os segundos quando o valor tem segundos (`09:30:15`, `2026-12-01T10:00:37`), e salvar não os descarta.
- **`time` em propriedade `DateTimeImmutable`** (o cast padrão do Arcano para colunas `time`): recebe o horário digitado no dia que a propriedade já tinha, ou em 1970-01-01 num registro novo.

Gravar de volta os `values` sem mexer nesses campos grava os mesmos valores, inclusive quando o recurso valida com uma classe `Input`.

## Personalizar um recurso

```php
namespace App\Admin;

use App\Models\Product;
use Arcano\ORM\Select;
use Nimbus\Admin\AdminAction;
use Nimbus\Admin\AdminField;
use Nimbus\Admin\AdminResource;
use Nimbus\Database\ArcanoManager;
use Nimbus\Validation\Attributes\Min;
use Pam\Http\Request;

final class ProductAdmin extends AdminResource
{
    protected string $entity = Product::class;

    public function fields(array $fields): array
    {
        $fields['price']->label('Preço (centavos)')->rules(new Min(0));
        $fields['description']->help('Aparece na página do produto.');
        $fields['sku']->searchable()->readonly();
        $fields['status'] = AdminField::select('status', ProductStatus::class)->filterable();
        unset($fields['internal_notes']);
        return $fields;
    }

    public function perPage(): int
    {
        return 50;
    }

    public function defaultSort(): ?array
    {
        return ['name', 'asc'];
    }

    public function title(object $entity): string
    {
        return $entity->name . ' (' . $entity->sku . ')';
    }

    public function query(Select $select, Request $request): Select
    {
        return $select->where('archived', false);
    }

    public function actions(): array
    {
        return [
            'archive' => new AdminAction('Arquivar', static function (array $products, ArcanoManager $arcano): string {
                $manager = $arcano->entityManager();
                foreach ($products as $product) {
                    $product->archived = true;
                    $manager->persist($product);
                }
                $manager->run();
                return count($products) . ' produtos arquivados.';
            }),
        ];
    }
}
```

`pam make:admin Product` cria esse arquivo em `app/Admin/ProductAdmin.php`.

Cada recurso recebe a sua cópia dos campos padrão. Dois recursos da mesma entidade (um da equipe de suporte com `role` em `readonly()`, outro do superadmin que edita tudo) não mudam os campos um do outro, mesmo na worker persistente do PAM, onde o painel monta os campos uma vez.

Outros pontos de extensão:

- `input()`: devolve uma classe `Input` que valida a entrada no lugar das regras dos campos; as propriedades com o nome dos campos são copiadas para a entidade.
- `saving($entity, $creating)`: roda depois de os campos serem escritos e antes de persistir (gerar slug, preencher autor).
- `AdminField::format(fn ($value, $entity) => ...)`: texto da célula na lista (`display`).
- `help()`: texto abaixo do campo no formulário.
- `onList()`, `onForm()`, `hidden()`, `sortable()`, `searchable()`, `filterable()`, `nullable()`, `required()`, `maxLength()`.
- `accept()`, `maxBytes()` e `directory()`: campos `file` e `image` ([Arquivos e imagens](#arquivos-e-imagens-file-e-image)).
- `new AdminAction('Arquivar', $handler, ability: 'update', destructive: true)`: `destructive` pede confirmação na tela.

### Arquivos e imagens (`file` e `image`)

```php
$fields['photo'] = AdminField::image('photo')->directory('products');
$fields['manual'] = AdminField::file('manual', disk: 's3')
    ->accept(['application/pdf'])
    ->maxBytes(5 * 1024 * 1024);
```

- Precisa do `Nimbus\Storage` (`StorageServiceProvider`, com `league/flysystem`) e do `pushinbr/nimbus` 0.8.22 ou mais novo. O segundo argumento é o nome do disco; sem ele, o disco padrão. Sem storage, `GET /admin/api/meta` falha com `LogicException` para qualquer usuário.
- A coluna guarda o caminho do arquivo no disco (uma `string`, `nullable` ou com padrão `''`).
- O nome é do servidor: 40 caracteres hexadecimais aleatórios e a extensão do tipo lido do conteúdo (`.bin` para tipos fora da lista de `UploadedFile`), dentro de `directory()`. O nome e o `Content-Type` enviados pelo cliente nunca entram no caminho nem decidem o tipo.
- `accept()` compara com o tipo lido do conteúdo (`finfo`): um `.php` renomeado para `.png` é `text/x-php` e é recusado. `image` aceita por padrão só `image/png`, `image/jpeg`, `image/webp` e `image/gif` (`AdminField::IMAGE_TYPES`): SVG fica de fora, porque pode levar script. `file` sem `accept()` aceita qualquer tipo.
- `maxBytes()` vale 10 MiB por padrão. Arquivo maior, tipo recusado ou upload cortado pelo servidor (`upload_max_filesize` do PHP ou do PAM) dão 422 no campo, nunca 500, ao criar (`POST`) e ao editar pelo `POST .../{id}/update`. A mensagem cita o menor dos dois limites. Um multipart mandado em `PUT` ou `PATCH` acima do limite de corpo do listener recebe 413 do servidor. No PAM 2.2.43 ou mais antigo, o request seguinte na mesma conexão keep-alive depois de um upload fica parado até o timeout; use o PAM 2.2.44 ou mais novo.
- Gravar sem mandar arquivo mantém o que o registro tem; mandar o caminho que o registro já tem (o app Vue faz isso) também. Nenhum outro caminho enviado pelo cliente muda a coluna: não há como apontar para outro arquivo do disco.
- `null` (ou vazio, no multipart) limpa o campo; num campo `required()`, é erro de validação, e criar sem arquivo também.
- Ao trocar ou limpar, o arquivo antigo é apagado **depois** de o registro ser gravado. Se a gravação falhar (erro do banco, exceção em `saving()`), o arquivo novo é apagado e o antigo fica. Excluir o registro não apaga o arquivo.
- Lista e formulário mostram o arquivo por um link temporário do disco (15 minutos): rota assinada nos discos locais (registre o `StorageServiceProvider` com `routes:`), URL pré-assinada no S3. Um disco sem link temporário usa a URL pública; sem nenhuma das duas, só o nome aparece. O painel nunca serve o arquivo pelo próprio controller.
- Em `image`, a lista mostra uma miniatura. A CSP do painel só carrega imagens do próprio domínio; para um disco em outro domínio (um bucket S3), libere a origem com `->allowImagesFrom('https://bucket.s3.amazonaws.com')` no painel. Sem isso, a célula mostra um link **Abrir**.
- Um campo recebe um arquivo só: `photo[]` com vários é inválido.

### Filhos de uma relação (`hasMany`)

Um campo `hasMany` mostra os registros filhos no detalhe do pai: na lista, o botão **View** de cada linha abre um painel com uma tabela por campo `hasMany`.

```php
use App\Models\Order;
use App\Models\OrderItem;

final class OrderAdmin extends AdminResource
{
    protected string $entity = Order::class;

    public function fields(array $fields): array
    {
        $fields['items'] = AdminField::hasMany('items', OrderItem::class)->label('Itens');
        return $fields;
    }
}

Admin::panel($app, '/admin')->resource(OrderAdmin::class)->resource(OrderItem::class);
```

- O nome do campo é o da relação `#[HasMany]` da entidade (`Order::$items`), e o segundo argumento é a entidade filha, que precisa de um recurso no painel.
- A tabela é a lista do recurso filho filtrada pelo pai (`GET /admin/api/resources/order-items?filter[order]={id}`), paginada com o `perPage` dele e com as colunas `onList` dele, menos a que aponta de volta para o pai. O `query()` e o `viewAny` do recurso filho valem como na página dele.
- **Edit** abre o formulário do filho na página dele (`?edit={id}`). **Criar** abre o formulário de criação do filho já com o pai escolhido (`?new=1&with.order={id}`).
- O recurso filho precisa de um campo `belongsTo` para a entidade pai, com a chave da relação (os campos padrão já têm), e esse campo precisa continuar `filterable`. Sem isso, ou sem recurso para a entidade filha, `GET /admin/api/meta` falha com `LogicException` dizendo o que falta, para qualquer usuário.
- Quem não tem `viewAny` na entidade filha não vê a tabela: o campo nem sai no `meta`.
- O campo nunca entra na lista do pai, no formulário nem no JSON de um registro, e a gravação do pai ignora uma chave com o nome dele.

A busca usa `LIKE` (no Postgres, `ILIKE`) nos campos `searchable` da lista; para tabelas grandes, crie índices nessas colunas ou restrinja a busca a uma coluna indexada.

## Ferramentas (`tool()`)

Outros pacotes adicionam telas ao painel com rotas próprias:

```php
use Nimbus\RouteRegistrar;

$panel->tool('reports', 'Relatórios', static function (RouteRegistrar $routes): void {
    $routes->get('', [ReportController::class, 'index']);           // GET  /admin/api/tools/reports
    $routes->post('{id}/rerun', [ReportController::class, 'rerun']); // POST /admin/api/tools/reports/{id}/rerun
}, ability: 'viewReports');
```

- Assinatura: `tool(string $name, string $label, \Closure $routes, string $ability = 'viewAdmin'): self`. O nome é um slug (`[a-z0-9][a-z0-9_-]*`) e não pode repetir.
- As rotas ficam em `{prefixo}/api/tools/{nome}`, atrás do mesmo middleware do painel (login, `viewAdmin`, CSRF nas escritas) e da ability da ferramenta (403 sem ela).
- `meta.tools` lista a ferramenta quando o usuário tem a ability. Para `viewAdmin` vale a regra do painel; qualquer outra ability precisa ser concedida por uma regra do Gate (`define`) ou por um hook `before()`: o `can()` do próprio principal ou um token com escopo `*` não basta.
- O app Vue mostra no menu as ferramentas que ele conhece. Hoje: `queues`, do `pushinbr/nimbus-queue-dashboard` (`QueueDashboard::admin($panel)`). A tela de filas mostra, por fila, pendentes, agendados, rodando e com falha, o processado e as falhas da última hora em barras por minuto, a lista de jobs por estado e, com `canManage`, repetir ou descartar jobs com falha (um, os selecionados ou todos). Ela consulta a API a cada 5 s só enquanto a aba está visível e a tela aberta.
- Uma ferramenta com nome que o app não conhece não aparece no menu; as rotas continuam disponíveis para outros clientes.

## Autorização

1. Toda rota exige a ability `viewAdmin` no `Gate`, e ela precisa estar definida com `define('viewAdmin', ...)` (ou decidida por um hook `before()`). Sem isso o painel responde 403 a todos, inclusive a tokens com escopo `*`.
2. Se a entidade tem policy (`$app->gate()->policy(Product::class, ProductPolicy::class)`) ou o Gate define a ability, o painel verifica `viewAny` (menu, lista, registro e opções), `create`, `update` e `delete`. `update` e `delete` são checados contra cada registro, e o resultado vai em `can` de cada item, que a tela usa para mostrar ou esconder os botões. Um campo que só aparece no formulário (`textarea`, `json` ou um campo com `onList(false)`) só vem em `values` nos registros em que o usuário tem `update`: quem só tem `viewAny` vê na lista e no registro apenas as colunas da lista. Por isso a busca (`q`) passa só pelas colunas da lista, e o filtro só por uma coluna da lista, por um campo em que o recurso chamou `filterable()` ou por um `belongsTo` pelo qual um `hasMany` do alvo lista os filhos: em qualquer outro campo, o `meta.total` diria o valor, um palpite por vez. Para buscar numa coluna, mostre-a na lista. A busca das opções de um `belongsTo` continua achando o registro pelo nome, título, label, e-mail ou slug que o rótulo da opção já mostra. Sem policy, `viewAdmin` basta. Uma policy sem o método da ability nega.
3. Um campo `belongsTo` segue as regras da entidade alvo: as opções (`options/{campo}`) e o filtro da lista aceitam só os registros que o `query()` do recurso alvo devolve, e nenhum quando o usuário não tem `viewAny` no alvo. Um id fora disso enviado na gravação é inválido (422). O registro para o qual o item editado já aponta continua aceito, para salvar outro campo não desfazer a relação, e aparece nas opções quando a tela pede `options/{campo}?record={id}` de um registro que o usuário pode editar.
4. As ações em massa conferem a ability de cada registro selecionado (`delete` para excluir, `update` ou a ability da `AdminAction` para as demais).
5. Ferramentas: a ability passada em `tool()` (veja acima).

O `pushinbr/nimbus-permission` (papéis e permissões) funciona pelo mesmo `Gate`: ele registra as abilities ou um hook `before()`, e o painel passa a respeitar papéis sem configuração extra.

## Segurança

- Escritas exigem `X-CSRF-TOKEN` (419 sem ele); o token vem em `meta.csrf`.
- As respostas do painel saem com `Cache-Control: no-store`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff` e a CSP `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; connect-src 'self'; ...` (`blob:` é a prévia local da imagem escolhida; `allowImagesFrom()` acrescenta origens a `img-src`). Não há script inline (a página recebe o prefixo e o endereço da API em atributos de um `<meta>`). `style-src` aceita `'unsafe-inline'` porque o Naive UI injeta o CSS dos componentes em tempo de execução.
- O app não busca nada fora do próprio domínio: nada de CDN, fontes externas ou ícones baixados.
- Os arquivos de `/admin/assets` são públicos (como qualquer estático), têm hash no nome e `Cache-Control: public, max-age=31536000, immutable`. Só nomes que existem em `resources/dist/assets` são servidos; `..`, barras e arquivos ocultos dão 404. Cada arquivo é lido uma vez por worker e comprimido com gzip uma vez quando o cliente aceita.
- Erros 403 e 404 nas telas viram uma página HTML curta; na API, problem+json.
- Ids de rota e de ação em massa são limitados (64 caracteres, 1.000 registros por ação).

## Textos

`->locale('pt_BR')` troca os textos embutidos (padrão `en`); `->messages(['save' => 'Gravar'])` substitui chaves avulsas, inclusive as da tela de filas (`queue_*`). As chaves estão em `AdminPanel::MESSAGES`.

O argumento `views:` de `Admin::panel()` foi descontinuado na 0.8.8: é ignorado e gera um aviso de depreciação, porque não há mais templates no servidor. Para telas novas use `tool()`.

## Interface e build

- Vue 3, Vue Router e Naive UI; listas, busca, filtros e formulários com `@fast-crud/fast-crud` (adaptador Naive), montados a partir de `meta`; layout e tokens de tema do soybean-admin copiados para `ui/src` com o aviso MIT (`NOTICE`).
- Tema claro e escuro com fundos sólidos, escolhido pelo sistema e guardado no navegador.
- Fontes em `packages/nimbus-admin/ui` (fora do arquivo do Composer); o build vai para `resources/dist`, que é versionado.

Para recompilar (Node 22):

```bash
cd packages/nimbus-admin/ui
npm ci
npm run build
```

O build é determinístico (hash do conteúdo no nome, sem data). O workflow `nimbus-admin UI` roda `npm ci && npm run build` e falha se `resources/dist` não bater com o que está no commit ou se JS + CSS passarem do orçamento de `ui/package.json` (`sizeBudget.gzipBytes`, 438.000 bytes). `npm run preview:fixtures` sobe o build em `http://127.0.0.1:4173/admin` com respostas de exemplo da API, sem PHP.

### Tamanho

Build da 0.8.8, gzip nível 9:

| Parte | Bruto | Gzip |
| --- | ---: | ---: |
| Primeira tela (`index-*.js` + `index-*.css`: Vue, rotas, layout, menu, tema) | 414,7 KB | 124,5 KB |
| Telas de recurso (`ResourceView-*`: fast-crud) | 544,3 KB | 151,3 KB |
| Componentes Naive compartilhados (`Add-*.js`: tabela, formulário, seletores) | 227,2 KB | 62,3 KB |
| Tela de filas (`QueuesView-*`) | 39,5 KB | 11,7 KB |
| Demais telas e auxiliares | 3,1 KB | 1,8 KB |
| **Total JS + CSS** | **1.228,9 KB** | **351,7 KB** |

## Testar

```php
public function test_admin_creates_products(): void
{
    $this->actingAs($admin);
    $meta = $this->getJson('/admin/api/meta')->assertOk();

    $this->client()->withCookiesFrom($meta)
        ->postJson('/admin/api/resources/products', ['name' => 'Caneca', 'price' => 2500], [
            $meta->json('csrf.header') => $meta->json('csrf.token'),
        ])
        ->assertCreated()
        ->assertJsonPath('data.title', 'Caneca');
    $this->assertDatabaseHas('products', ['name' => 'Caneca']);
}
```
