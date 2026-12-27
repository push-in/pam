<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin;

use Arcano\ORM\Select;
use Nimbus\Admin\Admin;
use Nimbus\Admin\AdminController;
use Nimbus\Admin\AdminResource;
use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Auth\SessionAuthenticator;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Testing\TestClient;
use Nimbus\Tests\Fixtures\Arcano\Author;
use Nimbus\Tests\Fixtures\Arcano\Post;
use Nimbus\Tests\Testing\ArcanoTestCase;
use Pam\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A belongsTo field offers and accepts only the target rows the user may list: the target
 * resource's query() scope and its viewAny ability, as the target's own pages do.
 */
#[CoversClass(AdminController::class)]
final class AdminRelationScopeTest extends ArcanoTestCase
{
    public function testOptionsAndFiltersLeaveOutRowsTheTargetResourceScopesOut(): void
    {
        $ids = $this->seedAuthors();
        $this->actingAs(new AdminUser('root'));

        $this->client()->getJson('/admin/api/resources/authors/' . $ids['grace'])->assertNotFound();
        $this->client()->getJson('/admin/api/resources/posts/options/author')->assertOk()
            ->assertExactJson(['data' => [['value' => (string) $ids['ada'], 'label' => 'Ada']]]);
        $this->client()->getJson('/admin/api/resources/posts/options/author?q=grace')->assertOk()->assertExactJson(['data' => []]);
        // The row of the post linked to Grace still says so; the filter takes Ada only.
        $this->client()->getJson('/admin/api/resources/posts')->assertOk()
            ->assertJsonPath('data.0.display.author', 'Grace Secret');
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['ada'])->assertOk()->assertJsonPath('meta.total', 0);
        // An author the scope hides is no filter at all: it matches no row, not every row.
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['grace'])->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function testAnIdOutsideTheTargetScopeIsInvalid(): void
    {
        $ids = $this->seedAuthors();
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();

        $browser->postJson('/admin/api/resources/posts', ['title' => 'Linked', 'author' => (string) $ids['grace']], $headers)
            ->assertUnprocessableEntity()->assertJsonValidationErrors(['author']);
        $this->assertDatabaseMissing('posts', ['title' => 'Linked']);

        $browser->postJson('/admin/api/resources/posts', ['title' => 'Linked', 'author' => (string) $ids['ada']], $headers)->assertCreated();
        $this->assertDatabaseHas('posts', ['title' => 'Linked', 'author_id' => $ids['ada']]);
    }

    public function testTheRecordAnEditedRowPointsToStaysAvailable(): void
    {
        $ids = $this->seedAuthors();
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();
        $post = '/admin/api/resources/posts/' . $ids['post'];

        $browser->getJson($post)->assertOk()->assertJsonPath('data.values.author', (string) $ids['grace']);
        $browser->getJson('/admin/api/resources/posts/options/author?record=' . $ids['post'])->assertOk()->assertExactJson(['data' => [
            ['value' => (string) $ids['ada'], 'label' => 'Ada'],
            ['value' => (string) $ids['grace'], 'label' => 'Grace Secret'],
        ]]);
        $browser->putJson($post, ['title' => 'Renamed', 'author' => (string) $ids['grace']], $headers)->assertOk();
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'title' => 'Renamed', 'author_id' => $ids['grace']]);

        $browser->putJson($post, ['title' => 'Moved', 'author' => (string) $ids['ada']], $headers)->assertOk();
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'author_id' => $ids['ada']]);

        // Once moved, the out-of-scope author is no longer the current one: it cannot come back.
        $browser->putJson($post, ['title' => 'Back', 'author' => (string) $ids['grace']], $headers)
            ->assertUnprocessableEntity()->assertJsonValidationErrors(['author']);
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'author_id' => $ids['ada']]);
        $browser->getJson('/admin/api/resources/posts/options/author?record=' . $ids['post'])->assertOk()
            ->assertExactJson(['data' => [['value' => (string) $ids['ada'], 'label' => 'Ada']]]);
    }

    public function testOptionsKeepTheCurrentRowOnlyForARecordTheUserMayUpdate(): void
    {
        $ids = $this->seedAuthors();
        $this->actingAs(new AdminUser('reader'));
        $this->client()->getJson('/admin/api/resources/posts/options/author?record=' . $ids['post'])->assertOk()
            ->assertExactJson(['data' => [['value' => (string) $ids['ada'], 'label' => 'Ada']]]);
        $this->client()->getJson('/admin/api/resources/posts/options/author?record=999')->assertOk()
            ->assertExactJson(['data' => [['value' => (string) $ids['ada'], 'label' => 'Ada']]]);
    }

    public function testWithoutViewAnyOnTheTargetThereIsNothingToPick(): void
    {
        $ids = $this->seedAuthors();
        $this->actingAs(new AdminUser('intern'));
        $this->client()->getJson('/admin/api/resources/authors')->assertForbidden();
        $this->client()->getJson('/admin/api/resources/posts/options/author')->assertOk()->assertExactJson(['data' => []]);
        $this->client()->getJson('/admin/api/resources/posts')->assertOk()->assertJsonPath('meta.total', 1);
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['ada'])->assertOk()->assertJsonPath('meta.total', 0);

        [$browser, $headers] = $this->browser();
        $browser->postJson('/admin/api/resources/posts', ['title' => 'Linked', 'author' => (string) $ids['ada']], $headers)
            ->assertUnprocessableEntity()->assertJsonValidationErrors(['author']);
        $this->assertDatabaseMissing('posts', ['title' => 'Linked']);
    }

    protected function createApplication(): App
    {
        $app = parent::createApplication();
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()
            ->define('viewAdmin', static fn (Principal $user): bool => true)
            ->policy(Author::class, ScopedAuthorPolicy::class)
            ->policy(Post::class, ScopedPostPolicy::class);
        Admin::panel($app, '/admin', loginUrl: '/login')
            ->resource(new ScopedAuthorAdmin())
            ->resource(Post::class);
        return $app;
    }

    /** @return array{TestClient, array<string, string>} A client with the session cookie and the CSRF header from meta. */
    private function browser(): array
    {
        $meta = $this->client()->getJson('/admin/api/meta')->assertOk();
        $header = $meta->json('csrf.header');
        $token = $meta->json('csrf.token');
        self::assertIsString($header);
        self::assertIsString($token);
        return [$this->client()->withCookiesFrom($meta), [$header => $token]];
    }

    /** @return array{ada: int, grace: int, post: int} */
    private function seedAuthors(): array
    {
        $manager = $this->arcano()->entityManager();
        $ada = new Author();
        $ada->name = 'Ada';
        $grace = new Author();
        $grace->name = 'Grace Secret';
        $post = new Post();
        $post->title = 'Old';
        $post->author = $grace;
        $manager->persist($ada)->persist($grace)->persist($post)->run();
        return ['ada' => (int) $ada->id, 'grace' => (int) $grace->id, 'post' => (int) $post->id];
    }
}

/** Authors visible in this panel: Ada only. */
final class ScopedAuthorAdmin extends AdminResource
{
    protected string $entity = Author::class;

    public function query(Select $select, Request $request): Select
    {
        return $select->where('name', 'Ada');
    }
}

final class ScopedAuthorPolicy
{
    public function viewAny(Principal $user): bool
    {
        return $user->identifier() !== 'intern';
    }

    public function create(Principal $user): bool
    {
        return true;
    }

    public function update(Principal $user, Author $author): bool
    {
        return true;
    }
}

/** Posts anyone may list and create; a reader may not update them. */
final class ScopedPostPolicy
{
    public function viewAny(Principal $user): bool
    {
        return true;
    }

    public function create(Principal $user): bool
    {
        return true;
    }

    public function update(Principal $user, Post $post): bool
    {
        return $user->identifier() !== 'reader';
    }
}
