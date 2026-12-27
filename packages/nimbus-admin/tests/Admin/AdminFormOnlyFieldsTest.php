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
 * A field only the form shows (a `textarea`, a `json` field, or one a resource takes off the
 * list) is for who may open the form: the list and the record, which need only `viewAny`,
 * carry its value only on the records the user may update.
 */
#[CoversClass(AdminController::class)]
final class AdminFormOnlyFieldsTest extends ArcanoTestCase
{
    public function testAUserWhoMayNotUpdateARecordDoesNotGetItsFormOnlyValues(): void
    {
        $posts = $this->seedPosts();
        $this->actingAs(new FormOnlyUser('editor'));

        $published = $this->row('/admin/api/resources/posts', $posts['published']);
        self::assertSame(['update' => false, 'delete' => false], $published['can']);
        self::assertSame(['title' => 'Published'], array_intersect_key($published['values'], ['title' => true, 'published' => true]));
        self::assertArrayNotHasKey('published', $published['display']);
        $show = $this->client()->getJson("/admin/api/resources/posts/{$posts['published']}")->assertOk()->json('data');
        self::assertIsArray($show);
        self::assertArrayNotHasKey('published', $show['values']);
        self::assertSame('Published', $show['values']['title']);
    }

    public function testTheFormGetsItsValuesWhereTheUserMayUpdate(): void
    {
        $posts = $this->seedPosts();

        $this->actingAs(new FormOnlyUser('editor'));
        $draft = $this->row('/admin/api/resources/posts', $posts['draft']);
        self::assertTrue($draft['can']['update']);
        self::assertFalse($draft['values']['published']);

        $this->actingAs(new FormOnlyUser('root'));
        $published = $this->row('/admin/api/resources/posts', $posts['published']);
        self::assertTrue($published['can']['update']);
        self::assertTrue($published['values']['published']);
    }

    protected function createApplication(): App
    {
        $app = parent::createApplication();
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()
            ->define('viewAdmin', static fn (Principal $user): bool => $user instanceof FormOnlyUser)
            ->policy(Post::class, FormOnlyPostPolicy::class);
        Admin::panel($app, '/admin', loginUrl: '/login')->resource(new FormOnlyPostAdmin());
        return $app;
    }

    /** @return array{id: string, values: array<string, mixed>, display: array<string, string>, can: array{update: bool, delete: bool}} */
    private function row(string $url, int $id): array
    {
        $data = $this->client()->getJson($url)->assertOk()->json('data');
        self::assertIsArray($data);
        foreach ($data as $item) {
            if (is_array($item) && ($item['id'] ?? null) === (string) $id) {
                /** @var array{id: string, values: array<string, mixed>, display: array<string, string>, can: array{update: bool, delete: bool}} $item */
                return $item;
            }
        }
        self::fail("The list has no row {$id}.");
    }

    /** @return array{published: int, draft: int} */
    private function seedPosts(): array
    {
        $manager = $this->arcano()->entityManager();
        $author = new Author();
        $author->name = 'Ada';
        $posts = [];
        foreach (['published' => true, 'draft' => false] as $key => $state) {
            $post = new Post();
            $post->title = ucfirst($key);
            $post->published = $state;
            $post->author = $author;
            $manager->persist($post);
            $posts[$key] = $post;
        }
        $manager->run();
        return ['published' => (int) $posts['published']->id, 'draft' => (int) $posts['draft']->id];
    }
}

/** Takes `published` off the list, as an app does to keep a field to the people who edit. */
final class FormOnlyPostAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Post::class);
    }

    public function fields(array $fields): array
    {
        $fields['published']->onList(false);
        return $fields;
    }
}

/** Everyone sees the posts; only root updates a published one. */
final class FormOnlyPostPolicy
{
    public function viewAny(Principal $user): bool
    {
        return true;
    }

    public function update(Principal $user, Post $post): bool
    {
        return $user->identifier() === 'root' || !$post->published;
    }

    public function delete(Principal $user, Post $post): bool
    {
        return false;
    }
}

final readonly class FormOnlyUser implements Principal
{
    public function __construct(private string $id)
    {
    }

    public function identifier(): string
    {
        return $this->id;
    }

    public function can(string $ability): bool
    {
        return false;
    }
}
