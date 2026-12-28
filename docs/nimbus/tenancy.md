# Multi-tenant

> Pacote `pushinbr/nimbus-tenancy` (separado do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-tenancy`. Namespaces e classes não mudaram.

`Nimbus\Tenancy` identifica o tenant (cliente, empresa, loja) de cada requisição e o deixa no escopo da requisição. Com o Arcano, `ArcanoTenancy::protect()` limita as consultas e gravações das entidades ao tenant atual.

## Tenant e resolver

O tenant implementa `Nimbus\Tenancy\Tenant`, com um identificador estável:

```php
namespace App\Models;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;
use Nimbus\Tenancy\Tenant;

#[Entity(role: 'company', table: 'companies')]
class Company implements Tenant
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string(63)')]
    public string $subdomain = '';

    public function identifier(): string
    {
        return (string) $this->id;
    }
}
```

O resolver implementa `Nimbus\Tenancy\TenantResolver` e encontra o tenant na requisição: subdomínio, cabeçalho, claim do token. Devolve `null` quando não encontra:

```php
namespace App\Tenancy;

use App\Models\Company;
use Nimbus\Database\ArcanoManager;
use Nimbus\Tenancy\Tenant;
use Nimbus\Tenancy\TenantResolver;
use Pam\Http\Request;

final readonly class SubdomainResolver implements TenantResolver
{
    public function __construct(private ArcanoManager $arcano) {}

    public function resolve(Request $request): ?Tenant
    {
        $host = strtolower($request->getHeader('host') ?? '');
        $subdomain = strstr($host, '.', true);
        if ($subdomain === false || $subdomain === '') {
            return null;
        }
        return $this->arcano->select(Company::class)->where('subdomain', $subdomain)->fetchOne();
    }
}
```

Compare com uma lista fixa de domínios quando o app fica atrás de proxy, e não confie num cabeçalho `x-tenant` vindo do cliente sem checar se o usuário pertence ao tenant.

## Resolver por requisição

`Nimbus\Middleware\ResolveTenantMiddleware` chama o resolver e registra o tenant no escopo da requisição, como `Tenant` e como `TenantContext`:

```php
use App\Tenancy\SubdomainResolver;
use Nimbus\Middleware\ResolveTenantMiddleware;

$container = $app->container();
$app->middleware(new ResolveTenantMiddleware($container->get(SubdomainResolver::class), $container));
```

Sem tenant, responde `404` em problem+json (`Tenant was not found.`). Com `required: false`, a requisição segue sem tenant, o que serve para rotas públicas como cadastro e login:

```php
$public = $app->prefix('api/public')
    ->middleware(new ResolveTenantMiddleware($resolver, $container, required: false));
$public->post('signup', [SignupController::class, 'store']);
```

Um middleware global (`$app->middleware()`) roda em todas as rotas; para misturar rotas com e sem tenant obrigatório, registre o middleware por grupo, como acima.

Nos handlers, injete o tenant:

```php
use Nimbus\Tenancy\Tenant;

public function show(Request $request, Response $response, Tenant $tenant): Response
{
    return $response->json(['tenant' => $tenant->identifier()]);
}
```

Numa rota com `required: false`, declare o tenant como opcional; ele chega `null` quando a requisição não tem tenant:

```php
use Nimbus\Tenancy\Tenant;

public function store(Request $request, Response $response, ?Tenant $tenant = null): Response
{
    return $response->json(['tenant' => $tenant?->identifier()]);
}
```

O valor vive só no escopo da requisição: duas requisições concorrentes no mesmo worker, de tenants diferentes, nunca enxergam o tenant uma da outra, e nada sobra para a próxima requisição.

## Proteger entidades no Arcano

Marque, no boot, os papéis que pertencem a um tenant:

```php
use App\Models\Invoice;
use App\Models\Order;
use Nimbus\Database\ArcanoManager;
use Nimbus\Tenancy\ArcanoTenancy;

$arcano = $app->container()->get(ArcanoManager::class);
ArcanoTenancy::protect($arcano, Order::class);                // coluna tenant_id
ArcanoTenancy::protect($arcano, Invoice::class, 'company_id');
```

Para cada papel protegido:

- toda consulta (`select()`, `repository()` e as relações que carregam o papel) recebe `WHERE <coluna> = <identificador do tenant>`;
- uma entidade nova recebe a coluna do tenant atual ao ser gravada;
- update e delete só alcançam entidades do tenant atual, levam a coluna do tenant no `WHERE` e recusam mudar a entidade de tenant;
- leitura e escrita sem `TenantContext` ativo lançam `LogicException`, em vez de devolver dados de todos os tenants.

A coluna precisa existir na tabela; declare-a na entidade e na migration. A propriedade pode ter outro nome (`#[Column(name: 'tenant_id')] public ?string $tenantId`): `protect()` aceita o nome da coluna ou o da propriedade, e uma coluna que o papel não mapeia falha na primeira gravação. Use `pushinbr/nimbus-tenancy` 0.8.1 ou mais novo, que exige o `pushinbr/nimbus` 0.8.2: antes deles, o `select()` não aplicava o escopo e o update não conferia o tenant. Um papel com mapper próprio precisa estender `Nimbus\Database\ArcanoTenantMapper`. `ArcanoTenancy::protect()` usa o `ArcanoManager::scopeRole()` do núcleo e exige o `ArcanoManager` montado pelo `ArcanoServiceProvider` (com o container da aplicação).

Fora de uma requisição (jobs, comandos, tinker), não há `TenantContext`. Um job de um tenant leva o identificador no payload e roda o trabalho dentro de `ArcanoTenancy::run()`:

```php
use Nimbus\Tenancy\ArcanoTenancy;
use Nimbus\Tenancy\Tenant;

$company = $arcano->select(Company::class)->wherePK($this->companyId)->fetchOne();

ArcanoTenancy::run($arcano, $company, function (Tenant $tenant) use ($arcano): void {
    // ... consultas limitadas ao tenant
});
```

`run()` abre o escopo com `Tenant` e `TenantContext`, esvazia o identity map do Arcano, devolve o que a função devolver e, ao terminar (inclusive com exceção), fecha o escopo e esvazia o identity map de novo. Abrir o escopo à mão com `beginScope()`/`endScope()` não basta num worker que roda jobs de vários tenants: as entidades do job do tenant A ficam no identity map, e uma relação lazy (`belongsTo` com o carregamento padrão) do job do tenant B é resolvida por ele, sem o `WHERE` do tenant. Depois do `run()`, as entidades carregadas antes ou dentro dele (o próprio tenant inclusive) ficam fora do identity map: carregue de novo o que for gravar depois. Troque todo `beginScope()`/`endScope()` de job por `run()`: enquanto um job do worker abrir o escopo à mão, ele deixa entidades no identity map, e só o próximo `run()` as descarta. A conexão e as transações abertas continuam, então um `run()` pode ficar dentro de uma transação.

O `run()` serve nos dois modos de [filas](filas.md): nos task workers (`pam start --task-workers`), cujo tick roda fora do escopo de requisição, e no `Background::run()` em processo separado. Use `pushinbr/nimbus-tenancy` 0.8.3 ou mais novo, que exige o `pushinbr/nimbus` 0.8.22: antes dele, o tick dos task workers rodava dentro do escopo de requisição e todo `run()` lançava `LogicException: A Nimbus container scope is already active.`

`run()` (como `beginScope()`) lança `LogicException` se já houver um escopo ativo na Fiber, como dentro de uma requisição. Use `pushinbr/nimbus-tenancy` 0.8.3 ou mais novo para ter `run()`.

### Escopo próprio numa consulta soma com o do tenant

O escopo do tenant é obrigatório (`Arcano\ORM\Select\RequiredScopeInterface`). Um escopo que a consulta passa soma com ele, e tirar o escopo da consulta não tira o do tenant:

```php
$arcano->repository(Order::class)->select()->scope(new SoftDeleteScope())->fetchAll(); // só os do tenant e não apagados
$arcano->repository(Order::class)->select()->scope()->fetchAll();                      // continua só os do tenant
$arcano->repository(Invoice::class)->select()->load('order', ['scope' => false])->fetchAll(); // order do tenant ou null
```

Vale para o select do repositório, para o `$arcano->select()` e para as relações carregadas por `load()` ou por promise. Só `Select::withoutRequiredScope()` lê as linhas de todos os tenants; use-o apenas em job de administração. As entidades que ele lê ficam no heap do ORM (o identity map), e uma promise lida depois resolve para elas sem consulta, mesmo sendo de outro tenant. O `ArcanoTenancy::run()` limpa o heap ao entrar e ao sair do tenant; fora dele, chame `$arcano->orm()->getHeap()->clean()` depois do job de administração.

Use `pushinbr/nimbus-tenancy` 0.8.3 ou mais novo, que exige o `pushinbr/arcano` 0.2.16. Antes deles, o escopo da consulta **substituía** o do tenant: `scope(...)`, `scope()` e a opção `scope` do `load()` liam as linhas de todos os tenants. Numa versão antiga, não use essas chamadas num papel protegido; filtre com `where()`.

O SQL escrito à mão (`$arcano->database()`, `query()`, `insert()`, o query builder do banco) fica fora da proteção: ponha o `WHERE tenant_id = ?` você mesmo.

### `exists` e `unique` não aplicam o escopo

As regras `exists` e `unique` contam linhas direto na tabela, sem o escopo do tenant. `exists:orders,id` aceita o id de um pedido de outro tenant, e uma fatura do tenant B fica apontando para o pedido do tenant A. Numa chave estrangeira para um papel protegido, ponha a coluna do tenant na regra:

```php
use Nimbus\Http\RequestData;
use Nimbus\Tenancy\Tenant;
use Nimbus\Validation\Rule;
use Nimbus\Validation\Validator;

public function store(Request $request, Response $response, Tenant $tenant): Response
{
    $data = Validator::make(RequestData::all($request), [
        'order_id' => ['required', 'integer', Rule::exists('orders', 'id')->where('tenant_id', $tenant->identifier())],
    ])->validate();
    // ...
}
```

Outra saída é carregar a entidade pelo repositório (`$arcano->repository(Order::class)->findByPK($id)`), que aplica o escopo e devolve `null` para a linha de outro tenant. O mesmo vale para `unique`: `Rule::unique('invoices', 'number')->where('tenant_id', $tenant->identifier())` deixa dois tenants usarem o mesmo número.

O papel do próprio tenant (`Company` acima) não deve ser protegido: o resolver precisa consultá-lo antes de existir um tenant.

## Testes

Num teste de feature, mande o que o resolver lê, por exemplo o cabeçalho `host`:

```php
$this->withHeader('host', 'acme.example.com')
    ->getJson('/api/orders')
    ->assertOk();
```
