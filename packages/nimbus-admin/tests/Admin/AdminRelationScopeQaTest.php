<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin;

use Nimbus\Admin\Admin;
use Nimbus\Admin\AdminController;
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
use PHPUnit\Framework\Attributes\CoversClass;

/** QA edge cases around belongsTo scoping (card #686). */
#[CoversClass(AdminController::class)]
final class AdminRelationScopeQaTest extends ArcanoTestCase
{
    public function testAnUnregisteredTargetStillOffersAndKeepsItsRows(): void
    {
        $ids = $this->seedRows();
        $this->actingAs(new AdminUser('root'));
        $this->client()->getJson('/admin/api/resources/posts/options/author')->assertOk()->assertExactJson(['data' => [
            ['value' => (string) $ids['ada'], 'label' => 'Ada'],
            ['value' => (string) $ids['grace'], 'label' => 'Grace Secret'],
        ]]);
        $this->client()->getJson('/admin/api/resources/posts?sort=title&dir=asc')->assertOk()->assertJsonPath('data.1.display.author', 'Grace Secret');
        [$browser, $headers] = $this->browser();
        $browser->getJson('/admin/api/resources/posts/' . $ids['post'])->assertOk()->assertJsonPath('data.values.author', (string) $ids['grace']);
        $browser->putJson('/admin/api/resources/posts/' . $ids['post'], ['title' => 'Renamed', 'author' => (string) $ids['grace']], $headers)->assertOk();
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'title' => 'Renamed', 'author_id' => $ids['grace']]);
    }

    public function testAFilterOnAnOutOfScopeIdMatchesNoRow(): void
    {
        $ids = $this->seedRows();
        $this->actingAs(new AdminUser('root'));
        // Same answer as an id that does not exist: the filter says nothing about the hidden row.
        $this->client()->getJson('/admin/api/resources/posts?sort=title&dir=asc&filter[author]=' . $ids['grace'])->assertOk()
            ->assertExactJson(['data' => [], 'meta' => ['total' => 0, 'page' => 1, 'perPage' => 25, 'lastPage' => 1]]);
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=999999')->assertOk()
            ->assertExactJson(['data' => [], 'meta' => ['total' => 0, 'page' => 1, 'perPage' => 25, 'lastPage' => 1]]);
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['ada'])->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.title', 'Mine');
    }

    public function testWithoutViewAnyTheCurrentStaysButNothingElse(): void
    {
        $ids = $this->seedRows();
        $this->actingAs(new AdminUser('intern'));
        [$browser, $headers] = $this->browser();
        $post = '/admin/api/resources/posts/' . $ids['post'];
        $browser->getJson($post)->assertOk()->assertJsonPath('data.values.author', (string) $ids['grace']);
        $browser->getJson('/admin/api/resources/posts/options/author?record=' . $ids['post'])->assertOk()
            ->assertExactJson(['data' => [['value' => (string) $ids['grace'], 'label' => 'Grace Secret']]]);
        $browser->putJson($post, ['title' => 'Kept', 'author' => (string) $ids['grace']], $headers)->assertOk();
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'title' => 'Kept', 'author_id' => $ids['grace']]);
        $browser->putJson($post, ['title' => 'Moved', 'author' => (string) $ids['ada']], $headers)
            ->assertUnprocessableEntity()->assertJsonValidationErrors(['author']);
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'title' => 'Kept', 'author_id' => $ids['grace']]);
    }

    public function testCraftedIdsAndRawForeignKeysDoNotLink(): void
    {
        $ids = $this->seedRows();
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();
        foreach (['0' . $ids['grace'], $ids['grace'] . ' ', $ids['grace'] . '.0', ' ' . $ids['grace'], '1 OR 1=1', $ids['grace'] + 0.0, [$ids['grace']]] as $i => $crafted) {
            $browser->postJson('/admin/api/resources/posts', ['title' => 'C' . $i, 'author' => $crafted], $headers);
            $this->assertDatabaseMissing('posts', ['author_id' => $ids['grace'], 'title' => 'C' . $i]);
        }
        $browser->postJson('/admin/api/resources/posts', ['title' => 'Raw', 'author' => (string) $ids['ada'], 'author_id' => (string) $ids['grace']], $headers);
        $this->assertDatabaseMissing('posts', ['title' => 'Raw', 'author_id' => $ids['grace']]);
        $browser->patchJson('/admin/api/resources/posts/' . $ids['mine'], ['author_id' => (string) $ids['grace']], $headers)->assertOk();
        $this->assertDatabaseHas('posts', ['id' => $ids['mine'], 'author_id' => $ids['ada']]);
    }

    public function testTheEditFormOfAnInScopeRelationPreselectsIt(): void
    {
        $ids = $this->seedRows();
        $this->actingAs(new AdminUser('root'));
        $this->client()->getJson('/admin/api/resources/posts/' . $ids['mine'])->assertOk()
            ->assertJsonPath('data.values.author', (string) $ids['ada'])
            ->assertJsonPath('data.display.author', 'Ada');
        $this->client()->getJson('/admin/api/resources/posts/options/author?record=' . $ids['mine'])->assertOk()
            ->assertExactJson(['data' => [['value' => (string) $ids['ada'], 'label' => 'Ada']]]);
    }

    protected function createApplication(): App
    {
        $app = parent::createApplication();
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()->define('viewAdmin', static fn (Principal $user): bool => true);
        $panel = Admin::panel($app, '/admin', loginUrl: '/login');
        if ($this->name() !== 'testAnUnregisteredTargetStillOffersAndKeepsItsRows') {
            $app->gate()->policy(Author::class, ScopedAuthorPolicy::class);
            $panel->resource(new ScopedAuthorAdmin());
        }
        $panel->resource(Post::class);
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

    /** @return array{ada: int, grace: int, post: int, mine: int} */
    private function seedRows(): array
    {
        $manager = $this->arcano()->entityManager();
        $ada = new Author();
        $ada->name = 'Ada';
        $grace = new Author();
        $grace->name = 'Grace Secret';
        $post = new Post();
        $post->title = 'Old';
        $post->author = $grace;
        $mine = new Post();
        $mine->title = 'Mine';
        $mine->author = $ada;
        $manager->persist($ada)->persist($grace)->persist($post)->persist($mine)->run();
        return ['ada' => (int) $ada->id, 'grace' => (int) $grace->id, 'post' => (int) $post->id, 'mine' => (int) $mine->id];
    }
}
