<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin;

use Nimbus\Admin\Admin;
use Nimbus\Admin\AdminController;
use Nimbus\Admin\AdminField;
use Nimbus\Admin\AdminResource;
use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Auth\SessionAuthenticator;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\SessionServiceProvider;
use PHPUnit\Framework\Attributes\CoversClass;

/** A child with two belongsTo fields to the parent: the hasMany field takes the one its relation's key names. */
#[CoversClass(AdminController::class)]
final class AdminHasManyKeysTest extends \Nimbus\Testing\TestCase
{
    use \Nimbus\Testing\RefreshDatabase;

    public function testTheBackReferenceIsTheBelongsToOfTheRelationKey(): void
    {
        $this->actingAs(new AdminUser('root'));
        $manager = $this->arcano()->entityManager();
        $red = new \Nimbus\Tests\Admin\Fixtures\Arcano\Team();
        $red->name = 'Red';
        $blue = new \Nimbus\Tests\Admin\Fixtures\Arcano\Team();
        $blue->name = 'Blue';
        $member = new \Nimbus\Tests\Admin\Fixtures\Arcano\Member();
        $member->name = 'Ana';
        $member->team = $blue;
        $member->formerTeam = $red;
        $manager->persist($red)->persist($blue)->persist($member)->run();

        $fields = $this->client()->getJson('/admin/api/meta')->assertOk()->json('resources.0.fields');
        self::assertIsArray($fields);
        $members = array_values(array_filter($fields, static fn (mixed $field): bool => is_array($field) && $field['name'] === 'members'))[0] ?? null;
        self::assertIsArray($members);
        self::assertSame(['resource' => 'members', 'field' => 'team'], $members['relation']);
        $this->client()->getJson('/admin/api/resources/members?filter[team]=' . $blue->id)->assertOk()->assertJsonPath('meta.total', 1);
        $this->client()->getJson('/admin/api/resources/members?filter[team]=' . $red->id)->assertOk()->assertJsonPath('meta.total', 0);
    }

    protected function createApplication(): App
    {
        $app = new App(discoverPackages: false);
        $app->provider(new \Nimbus\Database\ArcanoServiceProvider(
            new \Nimbus\Database\DatabaseConfig('default', ['default' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]),
            new \Nimbus\Database\ArcanoSchemaCompiler(__DIR__ . '/Fixtures/Arcano'),
            migrations: __DIR__ . '/Fixtures/migrations',
        ));
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()->define('viewAdmin', static fn (Principal $user): bool => true);
        Admin::panel($app, '/admin', loginUrl: '/login')
            ->resource(new class () extends AdminResource {
                protected string $entity = \Nimbus\Tests\Admin\Fixtures\Arcano\Team::class;

                public function fields(array $fields): array
                {
                    return $fields + ['members' => AdminField::hasMany('members', \Nimbus\Tests\Admin\Fixtures\Arcano\Member::class)];
                }
            })
            ->resource(\Nimbus\Tests\Admin\Fixtures\Arcano\Member::class);
        return $app;
    }
}
