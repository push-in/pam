# Painel administrativo

> Pacote `pushinbr/nimbus-admin` (separado do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-admin`. Namespaces e classes não mudaram.

`Nimbus\Admin` gera telas de listagem, criação, edição e exclusão para entidades do Arcano. É opcional: só existe no app que chama `Admin::panel()`. As telas são templates `.nim.php` renderizados no servidor, com CSS próprio (tema claro e escuro, sem dependência de JavaScript) e um script de 2 KB que só adiciona o alternador de tema, o "selecionar todos" e a confirmação de exclusão.

## Requisitos

- `ArcanoServiceProvider` (as entidades e o schema compilado).
- `SessionServiceProvider` (sessão, flash e CSRF).
- Um `Auth\Authenticator` no container, normalmente o `SessionAuthenticator` da tela de login do app.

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

| Método | Caminho | Ação |
| --- | --- | --- |
| GET | `/admin` | painel com a contagem de cada recurso |
| GET | `/admin/{recurso}` | lista: `q`, `f[campo]`, `sort`, `dir`, `page` |
| GET | `/admin/{recurso}/create` | formulário de criação |
| POST | `/admin/{recurso}` | grava o novo registro |
| GET | `/admin/{recurso}/{id}/edit` | formulário de edição |
| PUT | `/admin/{recurso}/{id}` | grava a edição (`_method=PUT`) |
| DELETE | `/admin/{recurso}/{id}` | exclui (`_method=DELETE`) |
| POST | `/admin/{recurso}/bulk` | ação em massa (`action`, `ids[]`) |

Visitante sem login vai para `loginUrl?redirect=/admin/...`; sem `loginUrl`, recebe 401. O slug do recurso vem do nome da classe no plural (`BlogPost` vira `blog-posts`).

## Campos a partir do Arcano

O painel lê o schema compilado e os atributos `#[Column]` da entidade:

| Coluna | Campo |
| --- | --- |
| `primary`, `bigPrimary` | `id` (só na lista) |
| `string(n)`, `char` | `text` com `maxlength` n; `email`/`url` pelo nome da propriedade |
| `text`, `longText` | `textarea` |
| `integer`, `bigInteger` | `number` |
| `float`, `decimal(p,s)` | `decimal` |
| `boolean` | `boolean` (checkbox) |
| `date`, `datetime`, `time` | campos de data e hora |
| `enum(a,b)` ou propriedade `BackedEnum` | `select` |
| `json` | `json` (textarea validado) |
| `#[BelongsTo]` | `belongsTo` (select com os registros do alvo) |

Coluna `nullable` aceita vazio; coluna sem `default` e não nula é obrigatória. Os atributos de validação do Nimbus na entidade (`#[Max]`, `#[Min]`, `#[Email]`, `#[In]`...) viram regras do campo.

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

O formulário traz o valor atual, e salvar sem mexer nele não muda a coluna. O campo de senha vem vazio: deixado em branco na edição, ele mantém o valor gravado; preenchido, grava o novo.

Num campo `json`, o JSON digitado é gravado se a propriedade puder recebê-lo. Uma propriedade `array` recebe o JSON decodificado. Uma propriedade `string` (coluna `json` sem typecast) recebe o texto como foi digitado, então `"dark"` e `null` continuam JSON na coluna, e salvar sem mexer não muda nada. Texto que não é JSON, ou um JSON que a propriedade não aceita (uma string numa propriedade `array`), dá erro de validação no campo, e nada é gravado.

### Datas, horas e fuso

O `<input type="datetime-local">` não tem fuso, então o painel usa o mesmo fuso para mostrar o valor e para ler o que foi digitado:

- **`datetime`** é um instante. A lista e o formulário mostram o valor no fuso do app (`date_default_timezone_get()`, que vem do `date.timezone` ou de `date_default_timezone_set()`), e o formulário lê o que foi digitado nesse fuso. O Arcano converte e grava no fuso da conexão ([`DB_TIMEZONE`](./banco.md#conexao), UTC por padrão).
- **`date` e `time`** são valores de calendário. Ficam no fuso da conexão, o mesmo em que o Arcano lê e grava, então o dia gravado não depende do fuso do app.
- **Segundos:** o formulário mostra os segundos quando o valor tem segundos, e salvar não os descarta.
- **`time` em propriedade `DateTimeImmutable`** (o cast padrão do Arcano para colunas `time`): recebe o horário digitado no dia que a propriedade já tinha, ou em 1970-01-01 num registro novo.

Salvar um formulário sem mexer nesses campos grava os mesmos valores, inclusive quando o recurso valida com uma classe `Input`.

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

- `input()`: devolve uma classe `Input` que valida o formulário no lugar das regras dos campos; as propriedades com o nome dos campos são copiadas para a entidade.
- `saving($entity, $creating)`: roda depois de os campos serem escritos e antes de persistir (gerar slug, preencher autor).
- `AdminField::format(fn ($value, $entity) => ...)`: texto da célula na lista.
- `onList()`, `onForm()`, `hidden()`, `sortable()`, `searchable()`, `filterable()`, `nullable()`, `required()`, `maxLength()`.

A busca usa `LIKE` (no Postgres, `ILIKE`) nos campos `searchable`; para tabelas grandes, crie índices nessas colunas ou restrinja a busca a uma coluna indexada.

## Autorização

1. Toda rota exige a ability `viewAdmin` no `Gate`, e ela precisa estar definida com `define('viewAdmin', ...)` (ou decidida por um hook `before()`). Sem isso o painel responde 403 a todos, inclusive a tokens com escopo `*`.
2. Se a entidade tem policy (`$app->gate()->policy(Product::class, ProductPolicy::class)`) ou o Gate define a ability, o painel verifica `viewAny` (lista e menu), `create`, `update` e `delete` contra a entidade. Sem policy, `viewAdmin` basta. Uma policy sem o método da ability nega.
3. Um campo `belongsTo` segue as regras da entidade alvo: as opções do formulário e do filtro da lista são só os registros que o `query()` do recurso alvo devolve, e nenhuma quando o usuário não tem `viewAny` no alvo. Um id fora disso enviado no formulário é inválido. O registro para o qual o item editado já aponta continua aceito e aparece na lista de opções, para salvar outro campo não desfazer a relação.

As ações em massa conferem a ability de cada registro selecionado (`delete` para excluir, `update` ou a ability da `AdminAction` para as demais).

## Segurança

- Formulários levam `@csrf`; sem token válido a resposta é 419.
- As respostas do painel saem com `Cache-Control: no-store`, `X-Frame-Options: DENY` e uma CSP que só permite recursos do próprio app.
- Erros 403 e 404 viram páginas do painel para navegadores e problem+json para clientes JSON.
- Ids de rota e de ação em massa são limitados (64 caracteres, 1.000 registros por ação).

## Textos e templates

`->locale('pt_BR')` troca os textos embutidos (padrão `en`); `->messages(['save' => 'Gravar'])` substitui chaves avulsas. Para trocar um template, passe `views:` com um diretório: um arquivo com o mesmo nome (`layout.nim.php`, `index.nim.php`, `form.nim.php`, `field.nim.php`, `dashboard.nim.php`, `error.nim.php`) tem prioridade sobre o do pacote.

```php
Admin::panel($app, '/admin', views: __DIR__ . '/resources/views/admin');
```

## Testar

```php
public function test_admin_creates_products(): void
{
    $this->actingAs($admin);
    $page = $this->get('/admin/products/create')->assertOk();
    preg_match('/name="_token" value="([^"]+)"/', $page->body(), $token);

    $this->client()->withCookiesFrom($page)
        ->post('/admin/products', ['_token' => $token[1], 'name' => 'Caneca', 'price' => '2500'])
        ->assertRedirect('/admin/products');
    $this->assertDatabaseHas('products', ['name' => 'Caneca']);
}
```
