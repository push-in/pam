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
use Nimbus\Testing\TestResponse;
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

        $this->client()->get('/admin/authors/' . $ids['grace'] . '/edit')->assertNotFound();
        $this->client()->get('/admin/posts/create')->assertOk()
            ->assertSee('>Ada</option>', false)
            ->assertDontSee('Grace Secret');
        // The list filter offers Ada only; the row of the post linked to Grace still says so.
        $this->client()->get('/admin/posts')->assertOk()
            ->assertSee('>Ada</option>', false)
            ->assertDontSee('>Grace Secret</option>', false);
    }

    public function testAnIdOutsideTheTargetScopeIsInvalid(): void
    {
        $ids = $this->seedAuthors();
        $this->actingAs(new AdminUser('root'));
        [$browser, $token] = $this->browser('/admin/posts/create');

        $browser->post('/admin/posts', ['_token' => $token, 'title' => 'Linked', 'author' => (string) $ids['grace']])
            ->assertRedirect('/admin/posts/create');
        $this->assertDatabaseMissing('posts', ['title' => 'Linked']);

        $browser->post('/admin/posts', ['_token' => $token, 'title' => 'Linked', 'author' => (string) $ids['ada']])
            ->assertRedirect('/admin/posts');
        $this->assertDatabaseHas('posts', ['title' => 'Linked', 'author_id' => $ids['ada']]);
    }

    public function testTheRecordAnEditedRowPointsToStaysAvailable(): void
    {
        $ids = $this->seedAuthors();
        $this->actingAs(new AdminUser('root'));
        [$browser, $token] = $this->browser('/admin/posts/' . $ids['post'] . '/edit');

        $browser->get('/admin/posts/' . $ids['post'] . '/edit')->assertOk()
            ->assertSee('value="' . $ids['grace'] . '" selected', false)
            ->assertSee('Grace Secret');
        $browser->post('/admin/posts/' . $ids['post'], ['_token' => $token, '_method' => 'PUT', 'title' => 'Renamed', 'author' => (string) $ids['grace']])
            ->assertRedirect('/admin/posts');
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'title' => 'Renamed', 'author_id' => $ids['grace']]);

        $browser->post('/admin/posts/' . $ids['post'], ['_token' => $token, '_method' => 'PUT', 'title' => 'Moved', 'author' => (string) $ids['ada']])
            ->assertRedirect('/admin/posts');
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'author_id' => $ids['ada']]);

        // Once moved, the out-of-scope author is no longer the current one: it cannot come back.
        $browser->post('/admin/posts/' . $ids['post'], ['_token' => $token, '_method' => 'PUT', 'title' => 'Back', 'author' => (string) $ids['grace']])
            ->assertRedirect('/admin/posts/' . $ids['post'] . '/edit');
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'author_id' => $ids['ada']]);
    }

    public function testWithoutViewAnyOnTheTargetThereIsNothingToPick(): void
    {
        $ids = $this->seedAuthors();
        $this->actingAs(new AdminUser('intern'));
        $this->client()->get('/admin/authors')->assertForbidden();
        $this->client()->get('/admin/posts/create')->assertOk()
            ->assertDontSee('>Ada</option>', false)
            ->assertDontSee('Grace Secret');

        [$browser, $token] = $this->browser('/admin/posts/create');
        $browser->post('/admin/posts', ['_token' => $token, 'title' => 'Linked', 'author' => (string) $ids['ada']])
            ->assertRedirect('/admin/posts/create');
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
            ->policy(Author::class, ScopedAuthorPolicy::class);
        Admin::panel($app, '/admin', loginUrl: '/login')
            ->resource(new ScopedAuthorAdmin())
            ->resource(Post::class);
        return $app;
    }

    /** @return array{TestClient, string} */
    private function browser(string $page): array
    {
        $response = $this->client()->get($page)->assertOk();
        return [$this->client()->withCookiesFrom($response), self::token($response)];
    }

    private static function token(TestResponse $response): string
    {
        preg_match('/name="_token" value="([a-f0-9]{40})"/', $response->body(), $match);
        self::assertArrayHasKey(1, $match, 'The page has a CSRF field.');
        return $match[1] ?? '';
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
