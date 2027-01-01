<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin;

use Nimbus\Admin\Admin;
use Nimbus\Admin\AdminController;
use Nimbus\Admin\AdminField;
use Nimbus\Admin\AdminResource;
use Nimbus\Admin\EntityMetadata;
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

/**
 * A hasMany field lists the children on the parent's detail through the child resource's own
 * list, filtered by its belongsTo field back to the parent.
 */
#[CoversClass(AdminController::class)]
#[CoversClass(AdminField::class)]
#[CoversClass(EntityMetadata::class)]
final class AdminHasManyTest extends ArcanoTestCase
{
    /** @var (\Closure(AdminPanelFixture): mixed)|null */
    private static ?\Closure $configure = null;

    private ?\Nimbus\Admin\AdminPanel $panel = null;

    protected function tearDown(): void
    {
        self::$configure = null;
        parent::tearDown();
    }

    public function testTheParentDescribesWhereItsChildrenAreListed(): void
    {
        $this->actingAs(new AdminUser('root'));

        $authors = $this->resourceMeta('authors');

        $posts = self::field($authors, 'posts');
        self::assertSame('hasMany', $posts['type']);
        self::assertSame(['resource' => 'posts', 'field' => 'author'], $posts['relation']);
        self::assertSame([false, false, false, false, true], [$posts['list'], $posts['form'], $posts['sortable'], $posts['filterable'], $posts['readonly']]);
        self::assertSame('Articles', $posts['label']);
    }

    public function testABelongsToOffTheListStillFiltersTheChildrenOfItsHasMany(): void
    {
        $ids = $this->seedAuthors(3, 2);
        $this->actingAs(new AdminUser('root'));

        self::assertSame(['resource' => 'posts', 'field' => 'author'], self::field($this->resourceMeta('authors'), 'posts')['relation']);
        self::assertTrue(self::field($this->resourceMeta('posts'), 'author')['filterable']);
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['ada'])->assertOk()->assertJsonPath('meta.total', 3);
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['grace'])->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function testThirtyChildrenMakeTwoPagesOfTheChildList(): void
    {
        $ids = $this->seedAuthors(30, 2);
        $this->actingAs(new AdminUser('root'));

        $first = $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['ada'])->assertOk();
        self::assertSame(['total' => 30, 'page' => 1, 'perPage' => 25, 'lastPage' => 2], $first->json('meta'));
        $second = $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['ada'] . '&page=2')->assertOk();
        $titles = array_column(is_array($second->json('data')) ? $second->json('data') : [], 'title');
        self::assertCount(5, $titles);
        self::assertSame([], array_filter($titles, static fn (mixed $title): bool => !is_string($title) || !str_starts_with($title, 'Ada ')));
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['grace'])->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function testAParentThatIsGoneHasNoChildrenRatherThanAllOfThem(): void
    {
        $ids = $this->seedAuthors(3, 2);
        $this->actingAs(new AdminUser('root'));
        $this->arcano()->database()->execute('DELETE FROM authors WHERE id = ?', [$ids['grace']]);

        $this->client()->getJson('/admin/api/resources/posts')->assertOk()->assertJsonPath('meta.total', 5);
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['ada'])->assertOk()->assertJsonPath('meta.total', 3);
        foreach ([(string) $ids['grace'], '999', $ids['ada'] . ' OR 1=1', str_repeat('9', 200), 'filter[author][]=' . $ids['ada']] as $value) {
            $query = str_starts_with($value, 'filter[') ? $value : 'filter[author]=' . rawurlencode($value);
            $list = $this->client()->getJson('/admin/api/resources/posts?' . $query)->assertOk();
            self::assertSame(['data' => [], 'meta' => ['total' => 0, 'page' => 1, 'perPage' => 25, 'lastPage' => 1]], $list->json(), $value);
        }
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=')->assertOk()->assertJsonPath('meta.total', 5);
    }

    public function testTheRecordAndItsFormNeverCarryTheChildren(): void
    {
        $ids = $this->seedAuthors(3, 0);
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();

        $record = $browser->getJson('/admin/api/resources/authors/' . $ids['ada'])->assertOk();
        self::assertSame(['id', 'name'], array_keys(is_array($record->json('data.values')) ? $record->json('data.values') : []));

        $browser->putJson('/admin/api/resources/authors/' . $ids['ada'], ['name' => 'Ada L.', 'posts' => []], $headers)->assertOk();
        $this->assertDatabaseHas('authors', ['id' => $ids['ada'], 'name' => 'Ada L.']);
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['ada'])->assertOk()->assertJsonPath('meta.total', 3);
    }

    public function testANewChildStartsWithTheParent(): void
    {
        $ids = $this->seedAuthors(0, 0);
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();

        $browser->postJson('/admin/api/resources/posts', ['title' => 'First', 'author' => (string) $ids['ada']], $headers)->assertCreated();

        $this->assertDatabaseHas('posts', ['title' => 'First', 'author_id' => $ids['ada']]);
    }

    public function testChildrenTheUserMayNotListAreLeftOut(): void
    {
        $ids = $this->seedAuthors(2, 0);
        $this->actingAs(new AdminUser('intern'));

        $authors = $this->resourceMeta('authors');

        self::assertNotContains('posts', array_column(self::fields($authors), 'name'));
        $this->client()->getJson('/admin/api/resources/posts?filter[author]=' . $ids['ada'])->assertForbidden();
    }

    public function testAMisconfiguredFieldFailsLoudlyForEveryUser(): void
    {
        $cases = [
            'no resource' => [
                static fn (AdminPanelFixture $panel) => $panel->authors(AdminField::hasMany('posts', Post::class))->posts(false),
                'The hasMany field posts of ' . Author::class . ' needs an admin resource for ' . Post::class . '.',
            ],
            'no such relation' => [
                static fn (AdminPanelFixture $panel) => $panel->authors(AdminField::hasMany('articles', Post::class)),
                Author::class . ' has no has-many relation articles to ' . Post::class . '.',
            ],
            'no way back' => [
                static fn (AdminPanelFixture $panel) => $panel->authors(AdminField::hasMany('posts', Post::class))->hideAuthorOnPosts(),
                'The admin resource of ' . Post::class . ' needs a filterable belongsTo field to ' . Author::class . ' for the hasMany field posts.',
            ],
        ];
        foreach ($cases as $case => [$configure, $message]) {
            self::$configure = $configure;
            $app = $this->createApplication();
            $panel = $this->panel;
            self::assertNotNull($panel);
            $arcano = $app->container()->get(\Nimbus\Database\ArcanoManager::class);
            self::assertInstanceOf(\Nimbus\Database\ArcanoManager::class, $arcano);
            $authors = $panel->resourceBySlug('authors');
            self::assertNotNull($authors);
            try {
                (new AdminController($panel, $app->container(), $arcano))->describe('authors', $authors);
                self::fail("The {$case} case was accepted.");
            } catch (\LogicException $wrong) {
                self::assertSame($message, $wrong->getMessage(), $case);
            }
        }
    }

    protected function createApplication(): App
    {
        $app = parent::createApplication();
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()
            ->define('viewAdmin', static fn (Principal $user): bool => true)
            ->policy(Post::class, InternCannotListPosts::class);
        $fixture = new AdminPanelFixture();
        if ($this->name() === 'testABelongsToOffTheListStillFiltersTheChildrenOfItsHasMany') {
            self::$configure = static fn (AdminPanelFixture $panel) => $panel->authors(AdminField::hasMany('posts', Post::class))->authorOffListOnPosts();
        }
        (self::$configure ?? static fn (AdminPanelFixture $panel) => $panel->authors(AdminField::hasMany('posts', Post::class)->label('Articles')))($fixture);
        $fixture->register($this->panel = Admin::panel($app, '/admin', loginUrl: '/login'));
        return $app;
    }

    /** @return array<string, mixed> */
    private function resourceMeta(string $slug): array
    {
        $resources = $this->client()->getJson('/admin/api/meta')->assertOk()->json('resources');
        self::assertIsArray($resources);
        foreach ($resources as $resource) {
            if (is_array($resource) && ($resource['slug'] ?? null) === $slug) {
                /** @var array<string, mixed> $resource */
                return $resource;
            }
        }
        self::fail("No {$slug} resource in meta.");
    }

    /**
     * @param array<string, mixed> $resource
     * @return list<array<string, mixed>>
     */
    private static function fields(array $resource): array
    {
        self::assertIsArray($resource['fields'] ?? null);
        /** @var list<array<string, mixed>> */
        return array_values(array_filter($resource['fields'], is_array(...)));
    }

    /**
     * @param array<string, mixed> $resource
     * @return array<string, mixed>
     */
    private static function field(array $resource, string $name): array
    {
        foreach (self::fields($resource) as $field) {
            if (($field['name'] ?? null) === $name) {
                return $field;
            }
        }
        self::fail("No {$name} field.");
    }

    /** @return array{TestClient, array<string, string>} */
    private function browser(): array
    {
        $meta = $this->client()->getJson('/admin/api/meta')->assertOk();
        $header = $meta->json('csrf.header');
        $token = $meta->json('csrf.token');
        self::assertIsString($header);
        self::assertIsString($token);
        return [$this->client()->withCookiesFrom($meta), [$header => $token]];
    }

    /** @return array{ada: int, grace: int} */
    private function seedAuthors(int $adaPosts, int $gracePosts): array
    {
        $manager = $this->arcano()->entityManager();
        $ada = new Author();
        $ada->name = 'Ada';
        $grace = new Author();
        $grace->name = 'Grace';
        $manager->persist($ada)->persist($grace);
        foreach ([[$ada, $adaPosts], [$grace, $gracePosts]] as [$author, $count]) {
            for ($index = 1; $index <= $count; ++$index) {
                $post = new Post();
                $post->title = "{$author->name} {$index}";
                $post->author = $author;
                $manager->persist($post);
            }
        }
        $manager->run();
        return ['ada' => (int) $ada->id, 'grace' => (int) $grace->id];
    }
}

/** The resources of a test panel, adjusted per case before the application is built. */
final class AdminPanelFixture
{
    private ?AdminField $children = null;

    private bool $posts = true;

    private bool $hideAuthor = false;

    private bool $authorOffList = false;

    public function authors(AdminField $children): self
    {
        $this->children = $children;
        return $this;
    }

    public function posts(bool $registered): self
    {
        $this->posts = $registered;
        return $this;
    }

    public function hideAuthorOnPosts(): self
    {
        $this->hideAuthor = true;
        return $this;
    }

    public function authorOffListOnPosts(): self
    {
        $this->authorOffList = true;
        return $this;
    }

    public function register(\Nimbus\Admin\AdminPanel $panel): void
    {
        $children = $this->children;
        $panel->resource(new class ($children) extends AdminResource {
            protected string $entity = Author::class;

            public function __construct(private readonly ?AdminField $children)
            {
                parent::__construct();
            }

            public function fields(array $fields): array
            {
                if ($this->children !== null) {
                    $fields[$this->children->name] = $this->children;
                }
                return $fields;
            }
        });
        if (!$this->posts) {
            return;
        }
        $hide = $this->hideAuthor;
        $offList = $this->authorOffList;
        $panel->resource(new class ($hide, $offList) extends AdminResource {
            protected string $entity = Post::class;

            public function __construct(private readonly bool $hide, private readonly bool $offList)
            {
                parent::__construct();
            }

            public function fields(array $fields): array
            {
                if ($this->hide) {
                    $fields['author']->hidden();
                }
                if ($this->offList) {
                    $fields['author']->onList(false);
                }
                return $fields;
            }
        });
    }
}

final class InternCannotListPosts
{
    public function viewAny(Principal $user): bool
    {
        return $user->identifier() !== 'intern';
    }

    public function create(Principal $user): bool
    {
        return true;
    }

    public function update(Principal $user, Post $post): bool
    {
        return true;
    }
}
