# Painel administrativo

> Pacote `pushinbr/nimbus-admin` (separado do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-admin`. Namespaces e classes não mudaram.

`Nimbus\Admin` cria um painel de listagem, criação, edição e exclusão para entidades do Arcano. É opcional: só existe no app que chama `Admin::panel()`.

Desde a 0.8.2 o painel é uma aplicação Vue 3 que vem compilada dentro do pacote (`resources/dist`) e conversa com uma API JSON em `{prefixo}/api`. O próprio pacote serve os arquivos no prefixo configurado; o app não precisa de Node, npm nem build. Até a 0.8.0 as telas eram templates `.nim.php` renderizados no servidor.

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
      "list": true, "form": true, "sortable": false, "filterable": true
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

- `values` são os valores crus que o formulário edita: id do registro relacionado em `belongsTo`, `Y-m-d`, `Y-m-d\TH:i:s` ou `H:i` em datas, o `value` do enum em `select`. Campos `password` nunca saem.
- `display` é o texto da célula na lista (o mesmo do `format()` do campo).
- `perPage` vai até 100; `sort` só aceita campos ordenáveis da lista; `filter` só campos `filterable` (`1`/`0` em booleanos).
- `GET /admin/api/resources/products/12` devolve `{"data": {...}}` com o mesmo item.

### Gravar

`POST /admin/api/resources/products` e `PUT|PATCH /admin/api/resources/products/12` recebem JSON com os campos do formulário e respondem `201`/`200` com `{"data": {...}}`. A chave primária e os campos `readonly` nunca são gravados. Com dado inválido a resposta é a mesma de qualquer `ValidationException` do Nimbus:

```http
HTTP/1.1 422 Unprocessable Content
Content-Type: application/problem+json; charset=utf-8

{"status": 422, "detail": "The submitted data is invalid.",
 "errors": {"name": ["O campo Name é obrigatório."], "category": ["O campo Category é inválido."]}}
```

(Os demais campos do problem+json, como `type`, `title` e `code`, seguem o renderizador de erros do app.)

`DELETE` responde 204. `POST .../bulk` recebe `{"action": "delete", "ids": ["3", "7"]}` (até 1.000 ids) e responde `{"message": "2 registros excluídos.", "count": 2}`; sem ids, 422.

`GET .../options/category?q=coz` devolve `{"data": [{"value": "3", "label": "Cozinha"}]}`, no máximo 500, filtrando pelos campos `searchable` do recurso alvo.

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

Coluna `nullable` aceita vazio; coluna sem `default` e não nula é obrigatória. Propriedades `password*`, `remember_token` e `secret` ficam fora da lista e do formulário. Os atributos de validação do Nimbus na entidade (`#[Max]`, `#[Min]`, `#[Email]`, `#[In]`...) viram regras do campo.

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

Outros pontos de extensão:

- `input()`: devolve uma classe `Input` que valida a entrada no lugar das regras dos campos; as propriedades com o nome dos campos são copiadas para a entidade.
- `saving($entity, $creating)`: roda depois de os campos serem escritos e antes de persistir (gerar slug, preencher autor).
- `AdminField::format(fn ($value, $entity) => ...)`: texto da célula na lista (`display`).
- `help()`: texto abaixo do campo no formulário.
- `onList()`, `onForm()`, `hidden()`, `sortable()`, `searchable()`, `filterable()`, `nullable()`, `required()`, `maxLength()`.
- `new AdminAction('Arquivar', $handler, ability: 'update', destructive: true)`: `destructive` pede confirmação na tela.

A busca usa `LIKE` (no Postgres, `ILIKE`) nos campos `searchable`; para tabelas grandes, crie índices nessas colunas ou restrinja a busca a uma coluna indexada.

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
2. Se a entidade tem policy (`$app->gate()->policy(Product::class, ProductPolicy::class)`) ou o Gate define a ability, o painel verifica `viewAny` (menu, lista, registro e opções), `create`, `update` e `delete`. `update` e `delete` são checados contra cada registro, e o resultado vai em `can` de cada item, que a tela usa para mostrar ou esconder os botões. Sem policy, `viewAdmin` basta. Uma policy sem o método da ability nega.
3. As ações em massa conferem a ability de cada registro selecionado (`delete` para excluir, `update` ou a ability da `AdminAction` para as demais).
4. Ferramentas: a ability passada em `tool()` (veja acima).

O `pushinbr/nimbus-permission` (papéis e permissões) funciona pelo mesmo `Gate`: ele registra as abilities ou um hook `before()`, e o painel passa a respeitar papéis sem configuração extra.

## Segurança

- Escritas exigem `X-CSRF-TOKEN` (419 sem ele); o token vem em `meta.csrf`.
- As respostas do painel saem com `Cache-Control: no-store`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff` e a CSP `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; ...`. Não há script inline (a página recebe o prefixo e o endereço da API em atributos de um `<meta>`). `style-src` aceita `'unsafe-inline'` porque o Naive UI injeta o CSS dos componentes em tempo de execução.
- O app não busca nada fora do próprio domínio: nada de CDN, fontes externas ou ícones baixados.
- Os arquivos de `/admin/assets` são públicos (como qualquer estático), têm hash no nome e `Cache-Control: public, max-age=31536000, immutable`. Só nomes que existem em `resources/dist/assets` são servidos; `..`, barras e arquivos ocultos dão 404. Cada arquivo é lido uma vez por worker e comprimido com gzip uma vez quando o cliente aceita.
- Erros 403 e 404 nas telas viram uma página HTML curta; na API, problem+json.
- Ids de rota e de ação em massa são limitados (64 caracteres, 1.000 registros por ação).

## Textos

`->locale('pt_BR')` troca os textos embutidos (padrão `en`); `->messages(['save' => 'Gravar'])` substitui chaves avulsas, inclusive as da tela de filas (`queue_*`). As chaves estão em `AdminPanel::MESSAGES`.

O argumento `views:` de `Admin::panel()` foi descontinuado na 0.8.2: é ignorado e gera um aviso de depreciação, porque não há mais templates no servidor. Para telas novas use `tool()`.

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

Build da 0.8.2, gzip nível 9:

| Parte | Bruto | Gzip |
| --- | ---: | ---: |
| Primeira tela (`index-*.js` + `index-*.css`: Vue, rotas, layout, menu, tema) | 419,5 KB | 126,1 KB |
| Telas de recurso (`ResourceView-*`: fast-crud) | 548,7 KB | 153,9 KB |
| Componentes Naive compartilhados (`Add-*.js`: tabela, formulário, seletores) | 228,6 KB | 63,1 KB |
| Tela de filas (`QueuesView-*`) | 39,6 KB | 11,8 KB |
| Demais telas e auxiliares | 3,1 KB | 1,8 KB |
| **Total JS + CSS** | **1.239,5 KB** | **356,7 KB** |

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
