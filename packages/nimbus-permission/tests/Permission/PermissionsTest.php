<?php

declare(strict_types=1);

namespace Nimbus\Tests\Permission;

use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Console\Kernel;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Permission\HasRoles;
use Nimbus\Permission\PermissionGate;
use Nimbus\Permission\PermissionMiddleware;
use Nimbus\Permission\Permissions;
use Nimbus\Permission\PermissionServiceProvider;
use Nimbus\Permission\PermissionSubject;
use Nimbus\Permission\RoleMiddleware;
use Nimbus\Permission\RoleOrPermissionMiddleware;
use Nimbus\Permission\TeamContext;
use Nimbus\Testing\TestClient;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Permissions::class)]
#[CoversClass(PermissionGate::class)]
#[CoversClass(PermissionMiddleware::class)]
#[CoversClass(RoleMiddleware::class)]
#[CoversClass(RoleOrPermissionMiddleware::class)]
#[CoversClass(PermissionServiceProvider::class)]
#[CoversClass(TeamContext::class)]
final class PermissionsTest extends TestCase
{
    private PermissionTestDatabase $database;

    protected function setUp(): void
    {
        $this->database = PermissionTestDatabase::create();
    }

    protected function tearDown(): void
    {
        Permissions::setDefault(null);
        $this->database->drop();
    }

    public function testRolesPermissionsAndDirectGrants(): void
    {
        $permissions = new Permissions($this->database->databases);
        $editor = $permissions->createRole('editor', permissions: ['posts.edit', 'posts.publish']);
        self::assertSame($editor->id, $permissions->createRole('editor')->id, 'Creating twice keeps one role.');
        $permissions->createPermission('posts.delete');

        $permissions->assignRole('user:1', 'editor');
        $permissions->assignRole('user:1', 'editor');
        $permissions->givePermissionTo('user:1', 'reports.view');

        self::assertSame(['editor'], $permissions->rolesOf('user:1'));
        self::assertSame(['posts.edit', 'posts.publish', 'reports.view'], $permissions->permissionsOf('user:1'));
        self::assertTrue($permissions->hasRole('user:1', ['admin', 'editor']));
        self::assertFalse($permissions->hasAllRoles('user:1', ['admin', 'editor']));
        self::assertTrue($permissions->hasPermission('user:1', 'posts.publish'));
        self::assertFalse($permissions->hasPermission('user:1', 'posts.delete'));
        self::assertSame([], $permissions->permissionsOf('user:2'));

        $permissions->revokePermissionFromRole('editor', 'posts.publish');
        self::assertFalse($permissions->hasPermission('user:1', 'posts.publish'));
        $permissions->revokePermissionTo('user:1', 'reports.view');
        $permissions->syncRoles('user:1', []);
        self::assertSame([], $permissions->permissionsOf('user:1'));

        self::assertTrue($permissions->deleteRole('editor'));
        self::assertFalse($permissions->deleteRole('editor'));
        self::assertTrue($permissions->deletePermission('posts.delete'));
        self::assertSame(['posts.edit', 'posts.publish', 'reports.view'], $permissions->permissions());

        $this->expectException(\InvalidArgumentException::class);
        $permissions->assignRole('user:1', 'missing');
    }

    public function testTeamsScopeAssignmentsAndTeamRoles(): void
    {
        $container = new Container();
        $permissions = new Permissions($this->database->databases, $container);
        $permissions->createRole('member', permissions: ['projects.view']);
        $permissions->createRole('owner', 'team-a', ['projects.delete']);
        $permissions->assignRole('user:1', 'member', 'team-a');
        $permissions->assignRole('user:1', 'owner', 'team-a');
        $permissions->givePermissionTo('user:1', 'profile.edit', Permissions::GLOBAL);

        self::assertSame(['profile.edit'], $permissions->permissionsOf('user:1'), 'Without a team only global grants apply.');
        self::assertSame(['member', 'owner'], $permissions->rolesOf('user:1', 'team-a'));
        self::assertSame(['profile.edit', 'projects.delete', 'projects.view'], $permissions->permissionsOf('user:1', 'team-a'));
        self::assertSame(['profile.edit'], $permissions->permissionsOf('user:1', 'team-b'));

        $container->beginScope();
        TeamContext::set($container, 'team-a');
        self::assertTrue($permissions->hasPermission('user:1', 'projects.delete'));
        $container->endScope();
        $container->beginScope();
        self::assertFalse($permissions->hasPermission('user:1', 'projects.delete'), 'The team does not leak into the next request.');
        $container->endScope();

        $this->expectException(\InvalidArgumentException::class);
        $permissions->assignRole('user:2', 'owner', 'team-b');
    }

    public function testRequestCacheAndSharedCacheAreInvalidatedByChanges(): void
    {
        $container = new Container();
        $cache = new Repository(new MemoryStore());
        $permissions = new Permissions($this->database->databases, $container, $cache);
        $permissions->createRole('viewer', permissions: ['a.view']);
        $permissions->assignRole('user:1', 'viewer');

        $queries = 0;
        $this->database->databases->onQuery(static function () use (&$queries): void {
            $queries++;
        });
        $container->beginScope();
        self::assertTrue($permissions->hasPermission('user:1', 'a.view'));
        $afterFirst = $queries;
        self::assertTrue($permissions->hasPermission('user:1', 'a.view'));
        self::assertSame(['viewer'], $permissions->rolesOf('user:1'));
        self::assertSame($afterFirst, $queries, 'Repeated checks in one request hit no database.');
        $container->endScope();

        // Another worker: same shared cache, cold request cache.
        $other = new Permissions($this->database->databases, new Container(), $cache);
        $before = $queries;
        self::assertTrue($other->hasPermission('user:1', 'a.view'));
        self::assertSame($before, $queries, 'The shared cache answers other workers.');

        $permissions->givePermissionToRole('viewer', 'a.export');
        self::assertTrue($other->hasPermission('user:1', 'a.export'), 'A change invalidates every worker.');
    }

    public function testGateHookMiddlewareAliasesAndHasRoles(): void
    {
        $app = new App(discoverPackages: false);
        $app->container()->instance(ArcanoDatabaseProvider::class, $this->database->databases);
        $app->provider(new PermissionServiceProvider());
        $app->get('/admin', static fn (Response $response): Response => $response->json(['ok' => true]))->auth()->middleware('role:admin|root');
        $app->get('/posts', static fn (Response $response): Response => $response->json(['ok' => true]))->auth()->middleware('permission:posts.edit');
        $app->get('/either', static fn (Response $response): Response => $response->json(['ok' => true]))->auth()->middleware('role_or_permission:admin|posts.edit');
        $app->get('/can', static fn (Response $response): Response => $response->json(['ok' => true]))->can('posts.edit');
        $app->boot();

        $permissions = Permissions::default();
        $permissions->createRole('writer', permissions: ['posts.edit']);
        $user = new PermissionUser(7);
        $user->assignRole('writer');
        self::assertTrue($user->hasPermissionTo('posts.edit'));
        self::assertSame(['writer'], $user->getRoleNames());

        $app->container()->instance(Authenticator::class, new class () implements Authenticator {
            public function authenticate(Request $request): ?Principal
            {
                return null;
            }
        });
        (new TestClient($app))->getJson('/posts')->assertUnauthorized();
        $writer = (new TestClient($app))->actingAs(new TokenPrincipal('permissionuser:7', ['*'], 'a'));
        $writer->getJson('/posts')->assertOk();
        $writer->getJson('/can')->assertOk();
        $writer->getJson('/either')->assertOk();
        $writer->getJson('/admin')->assertForbidden();

        $narrow = (new TestClient($app))->actingAs(new TokenPrincipal('permissionuser:7', ['orders:read'], 'b'));
        $narrow->getJson('/posts')->assertForbidden();
        self::assertFalse($app->gate()->check(new TokenPrincipal('permissionuser:7', ['orders:read'], 'c'), 'posts.edit'));
        self::assertTrue($app->gate()->check(new TokenPrincipal('permissionuser:7', ['posts.*'], 'd'), 'posts.edit'));

        $permissions->createRole('admin');
        $user->assignRole('admin');
        $writer->actingAs(new TokenPrincipal('permissionuser:7', ['*'], 'e'))->getJson('/admin')->assertOk();
    }

    /**
     * A token counts only the roles its scope names (`role:<name>`, `role:*` or `*`): a token
     * issued for `orders:read` does not open `role:` routes because its owner is an admin
     * (push-in/pam-team#430). Sessions and other principals keep every role.
     */
    public function testRoleMiddlewaresHonourTheTokenScope(): void
    {
        $app = new App(discoverPackages: false);
        $app->container()->instance(ArcanoDatabaseProvider::class, $this->database->databases);
        $app->provider(new PermissionServiceProvider());
        $app->get('/admin', static fn (Response $response): Response => $response->json(['ok' => true]))->auth()->middleware('role:admin|root');
        $app->get('/either', static fn (Response $response): Response => $response->json(['ok' => true]))->auth()->middleware('role_or_permission:admin|posts.edit');
        $app->boot();

        $permissions = Permissions::default();
        $permissions->createRole('admin');
        $permissions->createRole('writer', permissions: ['posts.edit']);
        (new PermissionUser(7))->assignRole('admin');
        (new PermissionUser(8))->assignRole('writer');

        $as = static fn (Principal $principal): TestClient => (new TestClient($app))->actingAs($principal);
        $token = static fn (int $user, array $abilities): TokenPrincipal => new TokenPrincipal('permissionuser:' . $user, $abilities, 't' . $user);

        // 1. A narrow token of an admin opens neither route.
        $narrow = $as($token(7, ['orders:read']));
        $narrow->getJson('/admin')->assertForbidden();
        $narrow->getJson('/either')->assertForbidden();
        $as($token(7, ['role:root', 'role:editor']))->getJson('/admin')->assertForbidden();

        // 2. A scope that names the role, all roles or everything keeps it.
        $as($token(7, ['*']))->getJson('/admin')->assertOk();
        $as($token(7, ['*']))->getJson('/either')->assertOk();
        $as($token(7, ['orders:read', 'role:admin']))->getJson('/admin')->assertOk();
        $as($token(7, ['orders:read', 'role:admin']))->getJson('/either')->assertOk();
        $as($token(7, ['role:*']))->getJson('/admin')->assertOk();
        $as($token(7, ['role:*']))->getJson('/either')->assertOk();
        // The scope does not grant a role the owner does not have.
        $as($token(8, ['role:*']))->getJson('/admin')->assertForbidden();

        // 3. The permission branch of role_or_permission: does not change.
        $as($token(8, ['posts.edit']))->getJson('/either')->assertOk();
        $as($token(8, ['orders:read']))->getJson('/either')->assertForbidden();

        // 4. A principal that is not a token keeps every role it has.
        $session = new class () implements Principal {
            public function identifier(): string
            {
                return 'permissionuser:7';
            }

            public function can(string $ability): bool
            {
                return false;
            }
        };
        $as($session)->getJson('/admin')->assertOk();
        $as($session)->getJson('/either')->assertOk();
    }

    public function testConsoleCommandsAndPermissionSubject(): void
    {
        $app = new App(discoverPackages: false);
        $app->container()->instance(ArcanoDatabaseProvider::class, $this->database->databases);
        $app->provider(new PermissionServiceProvider());
        $app->boot();
        $console = new Kernel($app, sys_get_temp_dir());

        self::assertSame(0, $console->call('permission:create-role', ['name' => 'auditor', 'permissions' => ['logs.read']]));
        self::assertSame(0, $console->call('permission:create-permission', ['name' => 'logs.export']));
        self::assertSame(0, $console->call('permission:assign-role', ['subject' => 'client:billing', 'role' => 'auditor']));
        self::assertSame(0, $console->call('permission:show'));
        self::assertStringContainsString('logs.read', $console->output());
        self::assertSame(0, $console->call('permission:show', ['subject' => 'client:billing']));
        self::assertStringContainsString('auditor', $console->output());
        self::assertSame(0, $console->call('permission:cache-reset'));

        $client = new PermissionSubject('client:billing');
        self::assertTrue($client->hasPermissionTo('logs.read'));
        self::assertFalse($client->hasAnyPermission(['logs.export']));
        $client->givePermissionTo('logs.export');
        self::assertSame(['logs.export', 'logs.read'], $client->getAllPermissions());
    }

    public function testUnknownAliasesAreRejected(): void
    {
        $app = new App(discoverPackages: false);
        $this->expectException(\InvalidArgumentException::class);
        $app->get('/x', static fn (Request $request, Response $response): Response => $response)->middleware('role:admin');
    }
}

final class PermissionUser
{
    use HasRoles;

    public function __construct(public int $id)
    {
    }
}
