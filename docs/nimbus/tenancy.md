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

O resolver implementa `Nimbus\Tenancy\TenantResolver` e encontra o tenant na requisição; devolve `null` quando não encontra. O pacote traz resolvers prontos. Os que leem uma chave (o subdomínio, o valor do cabeçalho, a do principal) procuram o tenant num `Nimbus\Tenancy\TenantRepository` do app:

```php
namespace App\Tenancy;

use App\Models\Company;
use Nimbus\Database\ArcanoManager;
use Nimbus\Tenancy\Tenant;
use Nimbus\Tenancy\TenantRepository;

final readonly class Companies implements TenantRepository
{
    public function __construct(private ArcanoManager $arcano) {}

    public function findByIdentifier(string $identifier): ?Tenant
    {
        return $this->arcano->select(Company::class)->where('subdomain', $identifier)->fetchOne();
    }
}
```

### Subdomínio

`SubdomainTenantResolver` pega o rótulo à esquerda de um dos domínios-base configurados:

```php
use Nimbus\Tenancy\SubdomainTenantResolver;

$resolver = new SubdomainTenantResolver($container->get(Companies::class), ['app.example.com']);
```

- `acme.app.example.com` (com ou sem porta) procura `acme`;
- um host fora da lista (`evil.com`, `acme.app.example.com.evil.com`) e o próprio domínio-base não têm tenant: o resolver nunca tira o tenant de um host qualquer;
- só um rótulo: `a.b.app.example.com` não tem tenant. Para um segundo nível, configure-o como domínio-base (`['app.example.com', 'eu.app.example.com']`); o mais longo vence, então `acme.eu.app.example.com` é `acme`;
- o rótulo segue as regras de DNS (letras, dígitos e hífen, até 63 caracteres).

Atrás de proxy, o host é o cabeçalho `Host` que o PAM entrega à requisição: configure o proxy para repassar o host do cliente e liste só os domínios do app.

**O subdomínio identifica o tenant, mas não autoriza o usuário.** O cliente manda o `Host` que quiser: com um token ou um cookie de sessão, um usuário de `acme` pode pedir `globex.app.example.com`. Quando os usuários podem pertencer a mais de um tenant (o caso do `ArcanoTenancy::protect()`, que filtra as linhas pelo tenant do escopo), use nas rotas autenticadas o `MemberTenantResolver` (abaixo) ou o `PrincipalTenantResolver`. O subdomínio sem checagem de pertença serve para rotas públicas (cadastro, login, a página da loja) e para apps em que cada usuário só existe num tenant.

### Cabeçalho, com pertença

Um cliente manda o cabeçalho que quiser, então `HeaderTenantResolver` exige a checagem de pertença: sem ela, o resolver não é construído. O tenant do cabeçalho só vale quando `$membership($tenant, $request)` devolve `true`; senão a requisição fica sem tenant, e o `ResolveTenantMiddleware` responde `404`:

```php
use Nimbus\Auth\Gate;
use Nimbus\Tenancy\HeaderTenantResolver;
use Nimbus\Tenancy\Tenant;
use Pam\Http\Request;

$resolver = new HeaderTenantResolver(
    $container->get(Companies::class),
    static function (Tenant $tenant, Request $request) use ($container, $memberships): bool {
        $user = $container->get(Gate::class)->principal();
        return $user !== null && $memberships->isMember($user->identifier(), $tenant->identifier());
    },
    header: 'X-Tenant', // o padrão
);
```

Registre o middleware de autenticação antes do de tenant, para a checagem enxergar o usuário. Valores vazios, maiores que 255 caracteres ou repetidos (dois cabeçalhos `X-Tenant`) não chegam ao repositório.

### Usuário autenticado

`PrincipalTenantResolver` usa o principal que a autenticação pôs no escopo da requisição. A função recebe o `Principal` e devolve a chave do tenant dele, por exemplo uma coluna do usuário:

```php
use Nimbus\Auth\Principal;
use Nimbus\Tenancy\PrincipalTenantResolver;

$resolver = new PrincipalTenantResolver(
    $container->get(Companies::class),
    $container,
    static fn (Principal $principal): ?string => $users->companyOf($principal->identifier()),
);
```

Sem principal, ou com `null`, a requisição fica sem tenant. O token do Nimbus (`TokenPrincipal`) carrega o `sub`, as abilities e o `jti`, e não outras claims do JWT; a chave do tenant vem do que o app guarda para o usuário.

### Pertença sobre outro resolver

`MemberTenantResolver` aplica a mesma checagem de pertença ao tenant que outro resolver encontrou: sem `true`, a requisição fica sem tenant, e o `ResolveTenantMiddleware` responde `404`. Numa rota autenticada, embrulhe o subdomínio nele:

```php
use Nimbus\Auth\Gate;
use Nimbus\Tenancy\MemberTenantResolver;
use Nimbus\Tenancy\Tenant;
use Pam\Http\Request;

$isMember = static function (Tenant $tenant, Request $request) use ($container, $memberships): bool {
    $user = $container->get(Gate::class)->principal();
    return $user !== null && $memberships->isMember($user->identifier(), $tenant->identifier());
};

$resolver = new MemberTenantResolver($subdomain, $isMember);
```

Como no cabeçalho, registre o middleware de autenticação antes do de tenant.

### Vários resolvers

`ChainTenantResolver` pergunta a cada um, na ordem, e o primeiro tenant encontrado vence. Numa rota autenticada, embrulhe a cadeia inteira no `MemberTenantResolver`: quando a pertença do cabeçalho falha, a cadeia passa ao subdomínio, e sem o decorador bastaria mandar o `Host` do tenant alvo:

```php
use Nimbus\Tenancy\ChainTenantResolver;
use Nimbus\Tenancy\HeaderTenantResolver;
use Nimbus\Tenancy\MemberTenantResolver;

$header = new HeaderTenantResolver($companies, $isMember);
$resolver = new MemberTenantResolver(new ChainTenantResolver($header, $subdomain), $isMember);
```

Não monte `new ChainTenantResolver($header, $subdomain)` sem o decorador numa rota autenticada.

Um resolver próprio continua possível: implemente `TenantResolver::resolve(Request $request): ?Tenant`.

## Resolver por requisição

`Nimbus\Middleware\ResolveTenantMiddleware` chama o resolver e registra o tenant no escopo da requisição, como `Tenant` e como `TenantContext`:

```php
use App\Tenancy\Companies;
use Nimbus\Middleware\ResolveTenantMiddleware;
use Nimbus\Tenancy\SubdomainTenantResolver;

$container = $app->container();
$resolver = new SubdomainTenantResolver($container->get(Companies::class), ['app.example.com']);
$app->middleware(new ResolveTenantMiddleware($resolver, $container));
```

Sem tenant, responde `404` em problem+json (`Tenant was not found.`). O exemplo usa só o subdomínio: numa rota autenticada com usuários em mais de um tenant, passe o `MemberTenantResolver` no lugar. Com `required: false`, a requisição segue sem tenant, o que serve para rotas públicas como cadastro e login:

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

### Escopo próprio numa consulta tira o filtro do tenant

No Arcano atual (0.2.15 e anteriores), uma consulta tem um escopo só, e o escopo que a consulta passa **substitui** o do tenant em vez de somar com ele. Num papel protegido, estas chamadas leem as linhas de todos os tenants:

```php
$arcano->repository(Order::class)->select()->scope(new SoftDeleteScope())->fetchAll(); // escopo próprio
$arcano->repository(Order::class)->select()->scope()->fetchAll();                      // escopo removido
$arcano->repository(Invoice::class)->select()->load('order', ['scope' => false])->fetchAll();
$arcano->repository(Invoice::class)->select()->load('order', ['scope' => new QueryScope([])])->fetchAll();
```

Até o `nimbus-tenancy` passar a usar o escopo obrigatório do Arcano (`RequiredScopeInterface`, em revisão), não chame `scope()` nem passe a opção `scope` no `load()` de um papel protegido. Para um filtro a mais, use `where()`, que soma com o escopo do tenant:

```php
$arcano->repository(Order::class)->select()->where('deleted_at', null)->fetchAll();
```

O SQL escrito à mão (`$arcano->database()`, `query()`, `insert()`, o query builder do banco) também fica fora da proteção: ponha o `WHERE tenant_id = ?` você mesmo.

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

## Jobs do tenant

Um job despachado durante uma requisição de tenant pode rodar no tenant dela sem levar o identificador no payload. O `TenantJobDispatcher` embrulha o job num `TenantJob` com o tenant do `TenantContext`, e o `TenantJobHandler` roda o job dentro do `ArcanoTenancy::run()` desse tenant:

```php
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Jobs\DatabaseJobQueue;
use Nimbus\Jobs\InvokableJobHandler;
use Nimbus\Jobs\JobCodec;
use Nimbus\Jobs\JobDispatcher;
use Nimbus\Jobs\JobWorker;
use Nimbus\Tenancy\TenantJob;
use Nimbus\Tenancy\TenantJobDispatcher;
use Nimbus\Tenancy\TenantJobHandler;

$container = $app->container();
$arcano = $container->get(ArcanoManager::class);
$codec = new JobCodec([SendInvoice::class, TenantJob::class]);
$queue = new DatabaseJobQueue($container->get(ArcanoDatabaseProvider::class), $codec);

// O que o app despacha passa pelo decorator.
$container->instance(JobDispatcher::class, new TenantJobDispatcher($queue, $container, $codec));

// O worker lê a fila direto e roda cada job no tenant dele. O 2º argumento busca o
// tenant pelo identifier() (aqui, o id), não pela chave dos resolvers (o subdomínio).
$app->background()->queue(new JobWorker($queue, new TenantJobHandler(
    new InvokableJobHandler($container),
    static fn (string $id): ?Company => $arcano->repository(Company::class)->findByPK((int) $id),
    $arcano,
    $codec,
)));
```

```php
public function store(Request $request, Response $response, JobDispatcher $jobs): Response
{
    // ...
    $jobs->dispatch(new SendInvoice($invoice->id));   // roda no tenant desta requisição
}
```

Dentro do `handle()` do job, os papéis protegidos já consultam e gravam no tenant certo, e `Tenant` e `TenantContext` vêm do container.

- O dispatcher grava o `identifier()` do tenant, e o handler busca o tenant de novo por ele na hora de rodar. Por isso o 2º argumento do `TenantJobHandler` busca pelo `identifier()`: um `TenantRepository` só serve quando a chave que os resolvers leem é o próprio `identifier()`. Quando os resolvers buscam outra chave (o subdomínio, o valor de um cabeçalho), passe uma função que carrega o tenant pelo `identifier()`, como no exemplo.
- Se o tenant foi apagado entre o despacho e a execução, ou se a busca devolveu um tenant com outro `identifier()` (o repositório dos resolvers no lugar da busca pelo `identifier()`), o job falha com `TenantNotFoundException` antes de rodar qualquer coisa, tenta de novo pela `RetryPolicy` e termina nos jobs falhos. Um job do tenant nunca roda sem ele nem em outro tenant.
- O `identifier()` precisa ser estável e nunca reaproveitado, como uma chave primária: os jobs pendentes e o cache do tenant ficam presos a ele. Um tenant novo que recebesse o identificador de um apagado herdaria os jobs pendentes e o cache do antigo enquanto o TTL não vencesse.
- Um job despachado fora de tenant (comando, agendador, outro job fora de `run()`) segue como antes, sem embrulho. O `Schedule` despacha direto na fila e não passa pelo decorator.
- Para despachar para um tenant escolhido, embrulhe você mesmo: `$jobs->dispatch(TenantJob::wrap($company->identifier(), new SendReport(1), $codec))`. O decorator não embrulha um `TenantJob` de novo.
- Numa fila persistente (banco, Redis), registre no `JobCodec` o `TenantJob` e cada job que ele leva (o `SendInvoice` do exemplo implementa `Nimbus\Jobs\SerializableJob`; o codec recusa outra classe), e passe o mesmo codec ao decorator e ao handler. O job vai como envelope do codec dentro do payload do `TenantJob`, então o limite de 64 KiB vale para o conjunto, e o payload do job perde dois níveis do limite de profundidade. O [painel de filas](painel-filas.md) mostra esses jobs como `nimbus.tenant-job`.
- Sem Arcano, passe o container no lugar do `ArcanoManager`: o handler abre um escopo com `Tenant` e `TenantContext` e o fecha no fim, inclusive com exceção.
- Nos task workers, vale a mesma versão mínima do `run()` (`pushinbr/nimbus` 0.8.22).

## Cache do tenant

O `TenantCache` é um `Repository` cujas chaves ficam no namespace do tenant atual (`tenant:<identifier()>:<versão>:`). Com ele, `put('settings')` no tenant A e `get('settings')` no tenant B não se cruzam. O isolamento vale também para tags, locks, contadores e `incrementWindow()`:

```php
use Nimbus\Cache\Cache;
use Nimbus\Cache\Repository;
use Nimbus\Redis\RedisCacheStore;
use Nimbus\Redis\RedisPool;
use Nimbus\Tenancy\TenantCache;

$store = new RedisCacheStore(RedisPool::fromEnvironment());
$central = new Repository($store);

$app->container()->instance(Repository::class, $central);                                  // rate limit, código fora de tenant
$app->container()->instance(TenantCache::class, new TenantCache($store, $app->container())); // serviços do tenant
Cache::useRepository($central);
```

```php
final readonly class CompanySettings
{
    public function __construct(private TenantCache $cache, private SettingsRepository $settings) {}

    public function all(): array
    {
        return $this->cache->remember('settings', 600, fn (): array => $this->settings->load());
    }
}
```

- Sem `TenantContext`, toda operação do `TenantCache` lança `LogicException`. Por isso ele fica **ao lado** do `Repository` central, e não no lugar dele: o `RateLimiter` usa o `Repository` do container, e o throttle do login roda antes de existir tenant. Para usar o store por tenant em outra composição, o `TenantCacheStore` é o decorator de `Store` por baixo do `TenantCache`.
- `flush()` no `TenantCache` apaga só o tenant atual. Ele troca a versão do tenant, como o flush de uma tag: as chaves antigas nunca mais são lidas e vencem pelo TTL. No Redis, uma chave sem TTL de antes do flush fica ocupando memória até ser removida, então prefira TTL. Os locks ficam fora da versão: um flush não solta um lock que alguém está segurando.
- A versão é lida uma vez por `TenantContext`, ou seja, uma vez por requisição ou por `run()`. Um flush feito por outro worker vale a partir da próxima requisição.
- O identificador entra codificado (`rawurlencode`) no prefixo. Não grave no `Repository` central chaves que comecem com `tenant:`.

## Testes

Num teste de feature, mande o que o resolver lê, por exemplo o cabeçalho `host`:

```php
$this->withHeader('host', 'acme.app.example.com')
    ->getJson('/api/orders')
    ->assertOk();
```
