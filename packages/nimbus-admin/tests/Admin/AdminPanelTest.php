<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin;

use Nimbus\Admin\Admin;
use Nimbus\Admin\AdminAction;
use Nimbus\Admin\AdminController;
use Nimbus\Admin\AdminField;
use Nimbus\Admin\AdminMeta;
use Nimbus\Admin\AdminMiddleware;
use Nimbus\Admin\AdminPanel;
use Nimbus\Admin\AdminResource;
use Nimbus\Admin\AdminShell;
use Nimbus\Admin\AdminToolMiddleware;
use Nimbus\Admin\EntityMetadata;
use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Auth\SessionAuthenticator;
use Nimbus\Database\ArcanoManager;
use Nimbus\RouteRegistrar;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Testing\TestClient;
use Nimbus\Tests\Fixtures\Arcano\Author;
use Nimbus\Tests\Fixtures\Arcano\Post;
use Nimbus\Tests\Testing\ArcanoTestCase;
use Nimbus\Validation\Attributes\Min;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Admin::class)]
#[CoversClass(AdminPanel::class)]
#[CoversClass(AdminResource::class)]
#[CoversClass(AdminField::class)]
#[CoversClass(AdminAction::class)]
#[CoversClass(AdminController::class)]
#[CoversClass(AdminMeta::class)]
#[CoversClass(AdminMiddleware::class)]
#[CoversClass(AdminToolMiddleware::class)]
#[CoversClass(AdminShell::class)]
#[CoversClass(EntityMetadata::class)]
final class AdminPanelTest extends ArcanoTestCase
{
    public function testGuestsGet401OnTheApiAndTheLoginRedirectOnTheShell(): void
    {
        $this->client()->getJson('/admin/api/meta')->assertUnauthorized();
        $this->client()->getJson('/admin/api/resources/posts')->assertUnauthorized();
        $this->client()->get('/admin/resources/posts?q=x')->assertRedirect('/login?redirect=%2Fadmin%2Fresources%2Fposts%3Fq%3Dx');
        $this->client()->get('/admin')->assertRedirect('/login?redirect=%2Fadmin');
        $this->client()->postJson('/admin/api/resources/posts', [])->assertStatus(419);

        $this->actingAs(new AdminUser('guest', admin: false));
        $this->client()->get('/admin')->assertForbidden()
            ->assertHeader('content-type', 'text/html; charset=utf-8')
            ->assertSee('You are not allowed to do this.');
        $this->client()->getJson('/admin/api/meta')->assertForbidden()->assertJsonPath('code', 3);
        $this->client()->getJson('/admin/api/tools/logs')->assertForbidden();
    }

    public function testMetaDescribesTheResourcesFieldsAndTexts(): void
    {
        $this->actingAs(new AdminUser('root'));
        $meta = $this->client()->getJson('/admin/api/meta')->assertOk()
            ->assertHeader('cache-control', 'no-store, private')
            ->assertHeader('x-frame-options', 'DENY')
            ->assertJsonPath('title', 'Back office')
            ->assertJsonPath('locale', 'en')
            ->assertJsonPath('messages.save', 'Store')
            ->assertJsonPath('messages.queue_retry', 'Retry')
            ->assertJsonPath('csrf.header', 'X-CSRF-TOKEN')
            ->assertJsonPath('user.name', 'root')
            ->assertJsonPath('resources.0.slug', 'authors')
            ->assertJsonPath('resources.0.perPage', 1)
            ->assertJsonPath('resources.0.defaultSort', ['field' => 'name', 'dir' => 'desc'])
            ->assertJsonPath('resources.1.slug', 'posts')
            ->assertJsonPath('resources.1.singular', 'Post')
            ->assertJsonPath('resources.1.primaryKey', 'id')
            ->assertJsonPath('resources.1.searchable', true)
            ->assertJsonPath('resources.1.defaultSort', ['field' => 'id', 'dir' => 'desc'])
            ->assertJsonPath('resources.1.actions', [['name' => 'publish', 'label' => 'Publish', 'confirm' => false]])
            ->assertJsonPath('resources.1.can', ['create' => true, 'update' => true, 'delete' => true]);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', (string) $meta->json('csrf.token'));

        $fields = $meta->json('resources.1.fields');
        self::assertIsArray($fields);
        self::assertSame(['id', 'title', 'published', 'author'], array_column($fields, 'name'));
        self::assertSame([
            'name' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'nullable' => false,
            'readonly' => false, 'maxLength' => 255, 'help' => '', 'options' => null, 'relation' => null,
            'list' => true, 'form' => true, 'sortable' => true, 'filterable' => false, 'file' => null,
        ], $fields[1]);
        self::assertSame(['resource' => 'authors'], $fields[3]['relation']);
        self::assertTrue($fields[3]['filterable']);
        self::assertSame('id', $fields[0]['type']);
        self::assertTrue($fields[0]['readonly']);
    }

    public function testListSearchesFiltersSortsAndPaginates(): void
    {
        $posts = $this->seedPosts();
        $this->actingAs(new AdminUser('root'));

        $list = $this->client()->getJson('/admin/api/resources/posts')->assertOk()
            ->assertJsonPath('meta', ['total' => 3, 'page' => 1, 'perPage' => 25, 'lastPage' => 1])
            ->assertJsonPath('data.0.title', 'Draft notes')
            ->assertJsonPath('data.2.title', 'Hello PAM');
        self::assertSame([
            'id' => (string) $posts['hello'],
            'title' => 'Hello PAM',
            'values' => ['id' => $posts['hello'], 'title' => 'Hello PAM', 'published' => true, 'author' => (string) $posts['ada']],
            'display' => ['id' => (string) $posts['hello'], 'title' => 'Hello PAM', 'published' => 'Yes', 'author' => 'Ada'],
            'can' => ['update' => true, 'delete' => true],
        ], $list->json('data.2'));

        self::assertSame(['Hello PAM'], $this->titles('/admin/api/resources/posts?q=pam'));
        self::assertSame(['Draft notes', 'Release notes'], $this->titles('/admin/api/resources/posts?filter[published]=0'));
        self::assertSame(['Release notes'], $this->titles('/admin/api/resources/posts?filter[author]=' . $posts['grace']));
        self::assertSame(['Draft notes', 'Hello PAM', 'Release notes'], $this->titles('/admin/api/resources/posts?sort=title&dir=asc'));
        self::assertSame(['Draft notes', 'Release notes', 'Hello PAM'], $this->titles('/admin/api/resources/posts?sort=nope'), 'Unknown sort keeps the default.');
        self::assertSame(['Hello PAM'], $this->titles('/admin/api/resources/posts?perPage=1&page=2&sort=title&dir=desc'));

        $this->client()->getJson('/admin/api/resources/authors')->assertOk()
            ->assertJsonPath('meta', ['total' => 2, 'page' => 1, 'perPage' => 1, 'lastPage' => 2])
            ->assertJsonPath('data.0.title', 'Grace');
        $this->client()->getJson('/admin/api/resources/authors?page=2')->assertJsonPath('data.0.title', 'Ada');
        $this->client()->getJson('/admin/api/resources/authors?perPage=5000')->assertJsonPath('meta.perPage', 100);
        $this->client()->getJson('/admin/api/resources/nothing')->assertNotFound();
        $this->client()->getJson('/admin/api/resources/posts/' . $posts['hello'])->assertOk()->assertJsonPath('data.title', 'Hello PAM');
        $this->client()->getJson('/admin/api/resources/posts/9999')->assertNotFound();
    }

    public function testSearchTreatsLikeWildcardsAsText(): void
    {
        $this->seedPosts();
        $manager = $this->arcano()->entityManager();
        $author = new Author();
        $author->name = 'Ada_Lovelace';
        foreach (['100% cotton', '100 cotton', 'a_b', 'axb', 'Bang! [x]', 'Bang [x]', 'back\\slash'] as $title) {
            $post = new Post();
            $post->title = $title;
            $post->published = false;
            $post->author = $author;
            $manager->persist($post);
        }
        $manager->run();
        $this->actingAs(new AdminUser('root'));

        self::assertSame(['100% cotton'], $this->titles('/admin/api/resources/posts?q=' . rawurlencode('100%')));
        self::assertSame(['a_b'], $this->titles('/admin/api/resources/posts?q=_'));
        self::assertSame(['Bang! [x]'], $this->titles('/admin/api/resources/posts?q=!'));
        self::assertSame(['Bang [x]', 'Bang! [x]'], $this->titles('/admin/api/resources/posts?q=' . rawurlencode('[x]') . '&sort=title&dir=asc'));
        self::assertSame(['back\\slash'], $this->titles('/admin/api/resources/posts?q=' . rawurlencode('\\')));
        self::assertSame(['100% cotton'], $this->titles('/admin/api/resources/posts?q=%25'));
        $this->client()->getJson('/admin/api/resources/posts?q=_')->assertJsonPath('meta.total', 1);
        $this->client()->getJson('/admin/api/resources/posts/options/author?q=_')->assertExactJson(['data' => [
            ['value' => (string) $author->id, 'label' => 'Ada_Lovelace'],
        ]]);
    }

    public function testCreateValidatesAndStores(): void
    {
        $posts = $this->seedPosts();
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();

        $browser->postJson('/admin/api/resources/posts', ['title' => '', 'author' => 999, 'published' => true], $headers)
            ->assertUnprocessableEntity()
            ->assertHeader('content-type', 'application/problem+json; charset=utf-8')
            ->assertJsonValidationErrors(['title' => 'The Title field is required.', 'author' => 'The Author field is invalid.']);
        $browser->postJson('/admin/api/resources/posts', ['title' => str_repeat('x', 256), 'author' => $posts['ada']], $headers)
            ->assertJsonValidationErrors(['title' => 'at most 255 characters']);
        // A list or an object for a field that takes one value is invalid, not an empty value.
        $browser->postJson('/admin/api/resources/posts', ['title' => ['Fresh'], 'author' => ['id' => $posts['ada']]], $headers)
            ->assertUnprocessableEntity()
            ->assertJsonValidationErrors(['title' => 'The Title field is invalid.', 'author' => 'The Author field is invalid.']);

        $created = $browser->postJson('/admin/api/resources/posts', ['title' => 'Fresh', 'author' => (string) $posts['ada'], 'published' => false, 'id' => 77], $headers)
            ->assertCreated()
            ->assertJsonPath('data.title', 'Fresh')
            ->assertJsonPath('data.values.author', (string) $posts['ada'])
            ->assertJsonPath('data.display.published', 'No');
        self::assertNotSame('77', $created->json('data.id'), 'The primary key is never written.');
        $this->assertDatabaseHas('posts', ['title' => 'Fresh', 'author_id' => $posts['ada'], 'published' => false]);

        // AuthorAdmin adds a rule: names need at least 2 characters.
        $browser->postJson('/admin/api/resources/authors', ['name' => 'X'], $headers)->assertUnprocessableEntity()->assertJsonValidationErrors(['name']);
        $this->assertDatabaseMissing('authors', ['name' => 'X']);
    }

    public function testWritesNeedTheCsrfToken(): void
    {
        $this->actingAs(new AdminUser('root'));
        [$browser] = $this->browser();

        $browser->postJson('/admin/api/resources/authors', ['name' => 'No token'])->assertStatus(419);
        $browser->postJson('/admin/api/resources/authors', ['name' => 'Wrong'], ['X-CSRF-TOKEN' => str_repeat('a', 40)])->assertStatus(419);
        $this->assertDatabaseCount('authors', 0);
    }

    public function testUpdateAndPoliciesProtectRecords(): void
    {
        $posts = $this->seedPosts();
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();

        $browser->putJson('/admin/api/resources/posts/' . $posts['draft'], ['title' => 'Edited', 'author' => $posts['grace'], 'published' => true], $headers)
            ->assertOk()->assertJsonPath('data.title', 'Edited')->assertJsonPath('data.display.author', 'Grace');
        $this->assertDatabaseHas('posts', ['id' => $posts['draft'], 'title' => 'Edited', 'published' => true, 'author_id' => $posts['grace']]);
        $browser->patchJson('/admin/api/resources/posts/' . $posts['draft'], ['title' => 'Patched'], $headers)->assertOk();
        $this->assertDatabaseHas('posts', ['id' => $posts['draft'], 'title' => 'Patched', 'published' => true, 'author_id' => $posts['grace']]);
        $browser->putJson('/admin/api/resources/posts/' . $posts['draft'], ['title' => 'No author'], $headers)
            ->assertUnprocessableEntity()->assertJsonValidationErrors(['author']);

        // PostPolicy: only root may change published posts.
        $this->actingAs(new AdminUser('editor'));
        [$editor, $editorHeaders] = $this->browser();
        $editor->getJson('/admin/api/resources/posts?sort=title&dir=asc')->assertOk()
            ->assertJsonPath('data.0.title', 'Hello PAM')
            ->assertJsonPath('data.0.can', ['update' => false, 'delete' => false])
            ->assertJsonPath('data.2.title', 'Release notes')
            ->assertJsonPath('data.2.can', ['update' => true, 'delete' => true]);
        $editor->putJson('/admin/api/resources/posts/' . $posts['hello'], ['title' => 'Nope'], $editorHeaders)->assertForbidden();
        $editor->deleteJson('/admin/api/resources/posts/' . $posts['hello'], null, $editorHeaders)->assertForbidden();
        $this->assertDatabaseHas('posts', ['id' => $posts['hello'], 'title' => 'Hello PAM']);
        $editor->putJson('/admin/api/resources/posts/9999', ['title' => 'Nope'], $editorHeaders)->assertNotFound();
    }

    public function testDeleteAndBulkActions(): void
    {
        $posts = $this->seedPosts();
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();

        $browser->deleteJson('/admin/api/resources/posts/' . $posts['draft'], null, $headers)->assertNoContent();
        $this->assertDatabaseMissing('posts', ['id' => $posts['draft']]);

        $browser->postJson('/admin/api/resources/posts/bulk', ['action' => 'publish', 'ids' => [$posts['release']]], $headers)
            ->assertOk()->assertExactJson(['message' => '1 published.', 'count' => 1]);
        $this->assertDatabaseHas('posts', ['id' => $posts['release'], 'published' => true]);

        $browser->postJson('/admin/api/resources/posts/bulk', ['action' => 'delete', 'ids' => [(string) $posts['hello'], (string) $posts['release']]], $headers)
            ->assertOk()->assertJsonPath('message', '2 records deleted.');
        $this->assertDatabaseCount('posts', 0);
        $browser->postJson('/admin/api/resources/posts/bulk', ['action' => 'explode', 'ids' => ['1']], $headers)->assertNotFound();
        $browser->postJson('/admin/api/resources/posts/bulk', ['action' => 'delete', 'ids' => []], $headers)
            ->assertJsonValidationErrors(['ids' => 'Select at least one record.']);
        $browser->postJson('/admin/api/resources/posts/bulk', ['action' => 'delete', 'ids' => array_map('strval', range(1, 1001))], $headers)
            ->assertJsonValidationErrors(['ids']);
    }

    public function testRelationOptions(): void
    {
        $posts = $this->seedPosts();
        $this->actingAs(new AdminUser('root'));

        $this->client()->getJson('/admin/api/resources/posts/options/author')->assertOk()->assertExactJson(['data' => [
            ['value' => (string) $posts['ada'], 'label' => 'Ada'],
            ['value' => (string) $posts['grace'], 'label' => 'Grace'],
        ]]);
        $this->client()->getJson('/admin/api/resources/posts/options/author?q=gra')->assertExactJson(['data' => [
            ['value' => (string) $posts['grace'], 'label' => 'Grace'],
        ]]);
        $this->client()->getJson('/admin/api/resources/posts/options/title')->assertNotFound();
    }

    public function testToolsAreListedAndRoutedByAbility(): void
    {
        $this->actingAs(new AdminUser('root'));
        $this->client()->getJson('/admin/api/meta')->assertJsonPath('tools', [
            ['name' => 'queues', 'label' => 'Queues', 'endpoint' => '/admin/api/tools/queues'],
            ['name' => 'logs', 'label' => 'Logs', 'endpoint' => '/admin/api/tools/logs'],
        ]);
        $this->client()->getJson('/admin/api/tools/queues')->assertOk()->assertExactJson(['tool' => 'queues', 'user' => 'root']);
        $this->client()->getJson('/admin/api/tools/queues/default/jobs')->assertOk()->assertExactJson(['queue' => 'default']);
        $this->client()->getJson('/admin/api/tools/secret')->assertForbidden();
        $this->client()->postJson('/admin/api/tools/queues/default/retry')->assertStatus(419);
        [$browser, $headers] = $this->browser();
        $browser->postJson('/admin/api/tools/queues/default/retry', [], $headers)->assertOk()->assertExactJson(['retried' => 'default']);

        // `viewQueues` is root's only; `viewSecret` has no Gate rule, so the user's can() does not open it.
        $this->actingAs(new AdminUser('editor'));
        $this->client()->getJson('/admin/api/meta')->assertJsonPath('tools', [
            ['name' => 'logs', 'label' => 'Logs', 'endpoint' => '/admin/api/tools/logs'],
        ]);
        $this->client()->getJson('/admin/api/tools/queues')->assertForbidden();
        $this->client()->getJson('/admin/api/tools/logs')->assertOk();
        $this->client()->getJson('/admin/api/tools/secret')->assertForbidden();
    }

    public function testToolNamesAreValidated(): void
    {
        $panel = Admin::panel(new App(false), '/other');
        $panel->tool('stats', 'Stats', static function (RouteRegistrar $routes): void {
        });
        $this->expectException(\LogicException::class);
        $panel->tool('stats', 'Stats', static function (RouteRegistrar $routes): void {
        });
    }

    public function testToolNamesMustBeSlugs(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Admin::panel(new App(false), '/other')->tool('../x', 'X', static function (RouteRegistrar $routes): void {
        });
    }

    public function testTheShellServesTheVueAppUnderThePrefix(): void
    {
        $this->actingAs(new AdminUser('root'));
        foreach (['/admin', '/admin/', '/admin/resources/posts', '/admin/tools/queues'] as $path) {
            $page = $this->client()->get($path)->assertOk()
                ->assertHeader('content-type', 'text/html; charset=utf-8')
                ->assertHeader('cache-control', 'no-store, private')
                ->assertHeader('content-security-policy', AdminMiddleware::CSP)
                ->assertSee('<title>Back office</title>', false)
                ->assertSee('data-base="/admin"', false)
                ->assertSee('data-api="/admin/api"', false)
                ->assertSee('src="/admin/assets/index-', false)
                ->assertDontSee('"./assets/', false);
            self::assertStringNotContainsString('<script>', $page->body(), 'No inline script: the CSP allows only same-origin files.');
        }
        $this->client()->getJson('/admin/api/nothing')->assertNotFound()->assertHeader('content-type', 'application/problem+json; charset=utf-8');
    }

    public function testAssetsAreServedImmutableAndSafely(): void
    {
        $assets = array_values(array_filter(
            scandir(AdminShell::DIST . '/assets') ?: [],
            static fn (string $name): bool => str_starts_with($name, 'index-') && str_ends_with($name, '.js'),
        ));
        self::assertNotSame([], $assets, 'resources/dist is built.');
        $file = $assets[0];
        $content = (string) file_get_contents(AdminShell::DIST . '/assets/' . $file);

        // Public, like any static file: guests load them too.
        $plain = $this->client()->get('/admin/assets/' . $file)->assertOk()
            ->assertHeader('content-type', 'text/javascript; charset=utf-8')
            ->assertHeader('cache-control', 'public, max-age=31536000, immutable')
            ->assertHeader('x-content-type-options', 'nosniff')
            ->assertHeaderMissing('content-encoding');
        self::assertSame($content, $plain->body());
        $gzip = $this->client()->get('/admin/assets/' . $file, ['accept-encoding' => 'br, gzip'])->assertOk()
            ->assertHeader('content-encoding', 'gzip')
            ->assertHeader('vary', 'accept-encoding');
        self::assertSame($content, gzdecode($gzip->body()));
        $this->client()->get('/admin/assets/' . $file, ['accept-encoding' => 'gzip;q=0'])->assertHeaderMissing('content-encoding');

        $css = array_filter(scandir(AdminShell::DIST . '/assets') ?: [], static fn (string $name): bool => str_ends_with($name, '.css'));
        foreach ($css as $name) {
            $this->client()->get('/admin/assets/' . $name)->assertOk()->assertHeader('content-type', 'text/css; charset=utf-8');
            self::assertDoesNotMatchRegularExpression('/radial-gradient|conic-gradient/', (string) file_get_contents(AdminShell::DIST . '/assets/' . $name));
        }

        foreach (['missing.js', '.hidden.js', '..%2Fcomposer.json', '..%2F..%2Fsrc%2FAdmin%2FAdmin.php', '%2E%2E%2Findex.html', 'index.html', '../index.html', '../../composer.json'] as $attempt) {
            self::assertSame(404, $this->client()->get('/admin/assets/' . $attempt)->status(), $attempt);
        }
    }

    public function testTheViewsArgumentIsDeprecatedAndIgnored(): void
    {
        $notices = [];
        set_error_handler(static function (int $level, string $message) use (&$notices): bool {
            $notices[] = $message;
            return true;
        }, E_USER_DEPRECATED);
        try {
            Admin::panel(new App(false), '/legacy', views: __DIR__);
            Admin::panel(new App(false), '/current');
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $notices);
        self::assertStringContainsString('pushinbr/nimbus-admin 0.8.8', $notices[0]);
        self::assertStringContainsString('$views argument of Admin::panel() is ignored', $notices[0]);
    }

    public function testDefaultFields(): void
    {
        $metadata = EntityMetadata::of($this->arcano()->orm()->getSchema(), Post::class);
        self::assertSame('id', $metadata->primaryKey);
        self::assertSame(['id', 'title', 'published', 'author'], array_keys($metadata->fields));
        self::assertSame('id', $metadata->fields['id']->type);
        self::assertSame('text', $metadata->fields['title']->type);
        self::assertSame(255, $metadata->fields['title']->maxLength);
        self::assertTrue($metadata->fields['title']->required);
        self::assertSame('boolean', $metadata->fields['published']->type);
        self::assertFalse($metadata->fields['published']->required);
        self::assertSame('belongsTo', $metadata->fields['author']->type);
        self::assertSame(Author::class, $metadata->fields['author']->target);
        self::assertSame(['author' => 'author_id'], $metadata->innerKeys);
        self::assertSame(120, EntityMetadata::of($this->arcano()->orm()->getSchema(), Author::class)->fields['name']->maxLength);

        self::assertSame('blog-posts', (new class (Post::class) extends AdminResource {
            public function slug(): string
            {
                return 'blog-' . parent::slug();
            }
        })->slug());
        self::assertSame('Created at', AdminField::headline('createdAt'));
        self::assertSame(['draft' => 'Draft'], AdminField::select('status', ['draft' => 'Draft'])->options);
    }

    protected function createApplication(): App
    {
        $app = parent::createApplication();
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()
            ->define('viewAdmin', static fn (Principal $user): bool => $user instanceof AdminUser && $user->admin)
            ->define('viewQueues', static fn (Principal $user): bool => $user->identifier() === 'root')
            ->policy(Post::class, PostPolicy::class);
        Admin::panel($app, '/admin', loginUrl: '/login', title: 'Back office')
            ->messages(['save' => 'Store'])
            ->resource(AuthorAdmin::class)
            ->resource(new PostAdmin())
            ->tool('queues', 'Queues', static function (RouteRegistrar $routes): void {
                $routes->get('', static fn (Response $response): Response => $response->json(['tool' => 'queues', 'user' => 'root']));
                $routes->get('{queue}/jobs', static fn (Request $request, Response $response): Response => $response->json(['queue' => $request->route('queue')]));
                $routes->post('{queue}/retry', static fn (Request $request, Response $response): Response => $response->json(['retried' => $request->route('queue')]));
            }, 'viewQueues')
            ->tool('logs', 'Logs', static function (RouteRegistrar $routes): void {
                $routes->get('', static fn (Response $response): Response => $response->json(['tool' => 'logs']));
            })
            ->tool('secret', 'Secret', static function (RouteRegistrar $routes): void {
                $routes->get('', static fn (Response $response): Response => $response->json(['tool' => 'secret']));
            }, 'viewSecret');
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

    /** @return list<string> */
    private function titles(string $url): array
    {
        $data = $this->client()->getJson($url)->assertOk()->json('data');
        self::assertIsArray($data);
        return array_map(static fn (mixed $item): string => is_array($item) && is_string($item['title'] ?? null) ? $item['title'] : '', array_values($data));
    }

    /** @return array<string, int> */
    private function seedPosts(): array
    {
        $arcano = $this->arcano();
        $manager = $arcano->entityManager();
        $ada = new Author();
        $ada->name = 'Ada';
        $grace = new Author();
        $grace->name = 'Grace';
        $posts = [];
        foreach ([['hello', 'Hello PAM', true, $ada], ['release', 'Release notes', false, $grace], ['draft', 'Draft notes', false, $ada]] as [$key, $title, $published, $author]) {
            $post = new Post();
            $post->title = $title;
            $post->published = $published;
            $post->author = $author;
            $manager->persist($post);
            $posts[$key] = $post;
        }
        $manager->run();
        return array_map(static fn (object $entity): int => (int) $entity->id, $posts + ['ada' => $ada, 'grace' => $grace]);
    }
}

final class AuthorAdmin extends AdminResource
{
    protected string $entity = Author::class;

    public function fields(array $fields): array
    {
        $fields['name']->rules(new Min(2));
        return $fields;
    }

    public function perPage(): int
    {
        return 1;
    }

    /** @return array{string, 'asc'|'desc'} */
    public function defaultSort(): array
    {
        return ['name', 'desc'];
    }
}

final class PostAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Post::class);
    }

    public function actions(): array
    {
        return ['publish' => new AdminAction('Publish', static function (array $posts, ArcanoManager $arcano): string {
            $manager = $arcano->entityManager();
            foreach ($posts as $post) {
                if ($post instanceof Post) {
                    $post->published = true;
                    $manager->persist($post);
                }
            }
            $manager->run();
            return count($posts) . ' published.';
        })];
    }
}

final class PostPolicy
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
        return $user->identifier() === 'root' || !$post->published;
    }

    public function delete(Principal $user, Post $post): bool
    {
        return $this->update($user, $post);
    }
}

final readonly class AdminUser implements Principal
{
    public function __construct(private string $id, public bool $admin = true)
    {
    }

    public function identifier(): string
    {
        return $this->id;
    }

    /** Claims `viewSecret`: a tool ability still needs a Gate rule. */
    public function can(string $ability): bool
    {
        return $ability === 'viewSecret';
    }
}
