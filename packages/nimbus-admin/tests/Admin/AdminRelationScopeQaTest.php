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
use Nimbus\Testing\TestResponse;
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
        $this->client()->get('/admin/posts/create')->assertOk()
            ->assertSee('>Ada</option>', false)->assertSee('>Grace Secret</option>', false);
        $this->client()->get('/admin/posts')->assertOk()->assertSee('Grace Secret');
        [$browser, $token] = $this->browser('/admin/posts/' . $ids['post'] . '/edit');
        $browser->get('/admin/posts/' . $ids['post'] . '/edit')->assertOk()
            ->assertSee('value="' . $ids['grace'] . '" selected', false);
        $browser->post('/admin/posts/' . $ids['post'], ['_token' => $token, '_method' => 'PUT', 'title' => 'Renamed', 'author' => (string) $ids['grace']])
            ->assertRedirect('/admin/posts');
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'title' => 'Renamed', 'author_id' => $ids['grace']]);
    }

    public function testAFilterOnAnOutOfScopeIdIsIgnored(): void
    {
        $ids = $this->seedRows();
        $this->actingAs(new AdminUser('root'));
        $this->client()->get('/admin/posts?f[author]=' . $ids['grace'])->assertOk()
            ->assertSee('Old')->assertSee('Mine')
            ->assertDontSee('value="' . $ids['grace'] . '" selected', false);
    }

    public function testWithoutViewAnyTheCurrentStaysButNothingElse(): void
    {
        $ids = $this->seedRows();
        $this->actingAs(new AdminUser('intern'));
        [$browser, $token] = $this->browser('/admin/posts/' . $ids['post'] . '/edit');
        $browser->get('/admin/posts/' . $ids['post'] . '/edit')->assertOk()
            ->assertSee('value="' . $ids['grace'] . '" selected', false)
            ->assertDontSee('>Ada</option>', false);
        $browser->post('/admin/posts/' . $ids['post'], ['_token' => $token, '_method' => 'PUT', 'title' => 'Kept', 'author' => (string) $ids['grace']])
            ->assertRedirect('/admin/posts');
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'title' => 'Kept', 'author_id' => $ids['grace']]);
        $browser->post('/admin/posts/' . $ids['post'], ['_token' => $token, '_method' => 'PUT', 'title' => 'Moved', 'author' => (string) $ids['ada']])
            ->assertRedirect('/admin/posts/' . $ids['post'] . '/edit');
        $this->assertDatabaseHas('posts', ['id' => $ids['post'], 'title' => 'Kept', 'author_id' => $ids['grace']]);
    }

    public function testCraftedIdsAndRawForeignKeysDoNotLink(): void
    {
        $ids = $this->seedRows();
        $this->actingAs(new AdminUser('root'));
        [$browser, $token] = $this->browser('/admin/posts/create');
        foreach (['0' . $ids['grace'], $ids['grace'] . ' ', $ids['grace'] . '.0', ' ' . $ids['grace'], '1 OR 1=1'] as $i => $crafted) {
            $browser->post('/admin/posts', ['_token' => $token, 'title' => 'C' . $i, 'author' => $crafted]);
            $this->assertDatabaseMissing('posts', ['author_id' => $ids['grace'], 'title' => 'C' . $i]);
        }
        $browser->post('/admin/posts', ['_token' => $token, 'title' => 'Raw', 'author' => (string) $ids['ada'], 'author_id' => (string) $ids['grace']]);
        $this->assertDatabaseMissing('posts', ['title' => 'Raw', 'author_id' => $ids['grace']]);
    }

    public function testTheEditFormOfAnInScopeRelationPreselectsIt(): void
    {
        $ids = $this->seedRows();
        $this->actingAs(new AdminUser('root'));
        $this->client()->get('/admin/posts/' . $ids['mine'] . '/edit')->assertOk()
            ->assertSee('value="' . $ids['ada'] . '" selected', false)
            ->assertDontSee('Grace Secret');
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

    /** @return array{TestClient, string} */
    private function browser(string $page): array
    {
        $response = $this->client()->get($page)->assertOk();
        preg_match('/name="_token" value="([a-f0-9]{40})"/', $response->body(), $match);
        return [$this->client()->withCookiesFrom($response), $match[1] ?? ''];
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
