# Papéis e permissões

> Pacote `pushinbr/nimbus-permission` (Nimbus 0.8.1 ou mais novo): `pam composer require pushinbr/nimbus-permission`. Referência de desenho: spatie/laravel-permission.

`Nimbus\Permission\Permissions` guarda papéis (roles) e permissões no banco do Arcano. Um papel tem permissões; um sujeito recebe papéis e permissões diretas, globais ou dentro de um time. O sujeito é o identificador do principal (`user:42`, o mesmo `Principal::identifier()` dos tokens do usuário), então o Gate e os middlewares leem as mesmas tabelas que o código grava.

## Tabelas

```php
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\Permission\PermissionTablesMigration;

$migrations->publish('create_permission_tables', PermissionTablesMigration::class);
$migrations->migrate();
```

Cria `permissions`, `roles`, `role_has_permissions`, `model_has_roles` e `model_has_permissions`. A coluna `team_id` é `''` para papéis e atribuições globais e nunca é nula, para que as chaves únicas valham em SQLite, MySQL e Postgres.

## Instalação no app

O `PermissionServiceProvider` é descoberto pelo `composer.json` do pacote. No boot, se o app registrou o `ArcanoServiceProvider`, ele:

- registra `Permissions` no container (com o `Cache\Repository` do app como cache compartilhado, se houver um);
- torna essa instância o padrão do trait `HasRoles`;
- adiciona o hook `PermissionGate` ao Gate;
- registra os aliases de middleware `role`, `permission` e `role_or_permission` e os comandos `permission:*`.

Sem banco o hook do Gate se abstém, então instalar o pacote não muda nada até existirem papéis atribuídos. Para outra configuração, registre a sua instância antes do boot: `$app->container()->instance(Permissions::class, new Permissions($databases, $app->container(), $cache, cacheSeconds: 600))`.

## Papéis, permissões e atribuições

O `Permissions` entra no container no boot. Numa rota ou controller, receba-o como parâmetro (`Permissions $permissions`). Num script, comando ou seeder, pegue-o do container depois do `$app->boot()`. No `bootstrap/app.php`, antes do boot, ele ainda não existe, e o `get()` lança `Unable to resolve parameter $database`.

```php
use Nimbus\Permission\Permissions;

$permissions = $app->container()->get(Permissions::class);

$permissions->createRole('editor', permissions: ['posts.edit', 'posts.publish']); // cria o que faltar
$permissions->assignRole('user:42', 'editor');
$permissions->givePermissionTo('user:42', 'reports.view');

$permissions->hasRole('user:42', ['admin', 'editor']);     // true: qualquer um da lista
$permissions->hasPermission('user:42', 'posts.publish');   // true: via papel
$permissions->permissionsOf('user:42');                    // ['posts.edit', 'posts.publish', 'reports.view']

$permissions->revokePermissionFromRole('editor', 'posts.publish');
$permissions->syncRoles('user:42', ['viewer']);
$permissions->deleteRole('editor');
```

Na entidade de usuário, o trait `HasRoles` dá os mesmos métodos sem repetir o sujeito:

```php
use Nimbus\Permission\HasRoles;

#[Entity(role: 'user', table: 'users')]
class User
{
    use HasRoles;

    #[Column(type: 'primary')]
    public ?int $id = null;
}

$user->assignRole('editor');
$user->hasPermissionTo('posts.edit');
$user->getRoleNames();
```

O sujeito do trait é `authIdentifier()` quando a entidade tem esse método (`Nimbus\Auth\AuthUser`), senão `{classe em minúsculas}:{id}` (`user:42`). Se os tokens do app usam outro formato, sobrescreva `permissionSubject()`. Para sujeitos que não são entidades (clientes de API, contas de serviço) use `new PermissionSubject('client:billing')`, que tem os mesmos métodos.

## Times

Com times, um papel pode ser global (`team_id` vazio) ou de um time, e a atribuição também. Dentro do time T valem as atribuições globais do sujeito e as do time T; fora de qualquer time, só as globais.

```php
use Nimbus\Permission\TeamContext;

$permissions->createRole('owner', 'team-7', ['projects.delete']); // papel do time
$permissions->assignRole('user:42', 'member', 'team-7');           // papel global atribuído no time
$permissions->hasPermission('user:42', 'projects.delete', 'team-7');

// Num middleware do app, depois de descobrir o time da requisição:
TeamContext::set($container, $teamId);
```

Os métodos com `?string $team = null` usam o `TeamContext` da requisição quando o argumento falta; `Permissions::GLOBAL` (`''`) força o escopo global. O `TeamContext` fica no escopo da requisição do container e some no fim dela, então não passa para a próxima requisição do worker.

## Gate

O hook `PermissionGate` faz uma permissão autorizar a ability de mesmo nome: `->can('posts.edit')`, `$app->gate()->allows('posts.edit')` e o middleware `permission:` passam quando o principal tem a permissão. Sem a permissão o hook devolve `null` e o Gate segue para policies, definições e escopos do token.

Um principal de token também precisa de um escopo que cubra a permissão (`*`, `posts.*` ou `posts.edit`): um token emitido só com `orders:read` não ganha `posts.edit` por causa de um papel do usuário.

## Middleware

```php
$app->get('/admin', AdminController::class)->auth()->middleware('role:admin|super-admin');
$app->post('/posts', [PostController::class, 'store'])->auth()->middleware('permission:posts.create');
$app->get('/reports', ReportController::class)->auth()->middleware('role_or_permission:admin|reports.view');
```

`|` separa alternativas (basta uma). Respondem `401` sem principal e `403` sem o papel ou a permissão. Coloque depois do `auth()`. `permission:` passa pelo Gate.

Num principal de token, `role:` e o ramo de papel do `role_or_permission:` contam só os papéis que o escopo do token cobre como `role:<nome>` (`role:admin`, `role:*` ou `*`). Um token emitido só com `orders:read` não passa em `role:admin` mesmo que o dono seja `admin`; para isso, o papel entra no escopo da emissão:

```php
$token = $tokens->issue('user:42', ['orders:read', 'role:admin'], ttlSeconds: 900);
```

O escopo não dá papel que o dono não tem, e sessão e outros principais que não são token continuam com todos os papéis. `$user->hasRole()` (`HasRoles`) lê o papel do usuário e não conhece o token; dentro de uma rota de token, prefira os middlewares ou o Gate. Sem aliases (`new App(discoverPackages: false)` sem o provider), use as classes: `new RoleMiddleware($container, ['admin'])`.

## Cache

Cada verificação carrega papéis e permissões do sujeito uma vez por requisição; o resultado fica no escopo da requisição e não sobrevive a ela. Com um `Cache\Repository` compartilhado (Redis, banco), o resultado também fica no cache por `cacheSeconds` (300 por padrão) entre requisições e workers.

Toda alteração feita por `Permissions` invalida os dois: a chave do cache compartilhado inclui uma versão que cada alteração incrementa. Alterações escritas direto nas tabelas precisam de `$permissions->forgetCachedPermissions()` ou `pam bin/nimbus permission:cache-reset`.

## Console

| Comando | O que faz |
| --- | --- |
| `permission:create-role editor posts.edit posts.publish [--team=T]` | cria o papel e dá as permissões |
| `permission:create-permission posts.delete` | cria a permissão |
| `permission:assign-role user:42 editor [--team=T]` | atribui o papel |
| `permission:show [user:42] [--team=T]` | lista papéis e permissões, ou o que o sujeito tem |
| `permission:cache-reset` | invalida o cache de todos os workers |
