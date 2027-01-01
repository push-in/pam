<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin;

use Nimbus\Admin\Admin;
use Nimbus\Admin\AdminController;
use Nimbus\Admin\AdminResource;
use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Auth\SessionAuthenticator;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Tests\Fixtures\Arcano\Author;
use Nimbus\Tests\Fixtures\Arcano\Post;
use Nimbus\Tests\Testing\ArcanoTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A field only the form shows is for who may update the record, so `q` and `filter` do not go
 * over it: otherwise a user with only viewAny reads its value from the totals, one guess at a time.
 */
#[CoversClass(AdminController::class)]
final class AdminFormOnlyQueryTest extends ArcanoTestCase
{
    public function testSearchTellsNothingAboutAFormOnlyText(): void
    {
        $this->seedPosts(['secret-4821' => true]);
        $this->actingAs(new FormOnlyQueryUser());

        $row = $this->client()->getJson('/admin/api/resources/posts')->assertOk()->json('data.0');
        self::assertIsArray($row);
        self::assertArrayNotHasKey('title', $row['values']);
        $totals = [];
        foreach (['secret-48', 'secret-49', 'nothing'] as $search) {
            $totals[$search] = $this->client()->getJson('/admin/api/resources/posts?q=' . $search)->assertOk()->json('meta.total');
        }
        self::assertSame(['secret-48' => 1, 'secret-49' => 1, 'nothing' => 1], $totals);
        self::assertFalse($this->client()->getJson('/admin/api/meta')->assertOk()->json('resources.0.searchable'));
    }

    public function testFilterTellsNothingAboutAFormOnlyBoolean(): void
    {
        $this->seedPosts(['on' => true, 'off' => false]);
        $this->actingAs(new FormOnlyQueryUser());

        self::assertSame(2, $this->client()->getJson('/admin/api/resources/posts?filter[published]=1')->assertOk()->json('meta.total'));
        self::assertSame(2, $this->client()->getJson('/admin/api/resources/posts?filter[published]=0')->assertOk()->json('meta.total'));
    }

    public function testAFilterOnlyFieldTheResourceAskedForStillFilters(): void
    {
        $this->seedPosts(['on' => true, 'off' => false]);
        $this->actingAs(new FormOnlyQueryUser());

        self::assertSame(1, $this->client()->getJson('/admin/api/resources/filter-only-posts?filter[published]=1')->assertOk()->json('meta.total'));
    }

    protected function createApplication(): App
    {
        $app = parent::createApplication();
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()
            ->define('viewAdmin', static fn (Principal $user): bool => $user instanceof FormOnlyQueryUser)
            ->policy(Post::class, FormOnlyQueryPolicy::class);
        Admin::panel($app, '/admin', loginUrl: '/login')
            ->resource(new FormOnlyQueryPostAdmin())
            ->resource(new FilterOnlyPostAdmin());
        return $app;
    }

    /** @param array<string, bool> $posts title => published */
    private function seedPosts(array $posts): void
    {
        $manager = $this->arcano()->entityManager();
        $author = new Author();
        $author->name = 'Ada';
        foreach ($posts as $title => $published) {
            $post = new Post();
            $post->title = $title;
            $post->published = $published;
            $post->author = $author;
            $manager->persist($post);
        }
        $manager->run();
    }
}

/** Keeps the title and the published flag to the people who edit. */
final class FormOnlyQueryPostAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Post::class);
    }

    public function fields(array $fields): array
    {
        $fields['title']->onList(false);
        $fields['published']->onList(false);
        return $fields;
    }
}

/** Shows the flag nowhere, but asks for a filter on it. */
final class FilterOnlyPostAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Post::class);
    }

    public function slug(): string
    {
        return 'filter-only-posts';
    }

    public function fields(array $fields): array
    {
        $fields['published']->onList(false)->onForm(false)->filterable();
        return $fields;
    }
}

/** Lists every post, updates none. */
final class FormOnlyQueryPolicy
{
    public function viewAny(Principal $user): bool
    {
        return true;
    }

    public function update(Principal $user, Post $post): bool
    {
        return false;
    }

    public function delete(Principal $user, Post $post): bool
    {
        return false;
    }
}

final readonly class FormOnlyQueryUser implements Principal
{
    public function identifier(): string
    {
        return 'viewer';
    }

    public function can(string $ability): bool
    {
        return false;
    }
}
