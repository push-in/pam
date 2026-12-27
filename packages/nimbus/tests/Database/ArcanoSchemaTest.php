<?php

declare(strict_types=1);

namespace Nimbus\Tests\Database;

use Arcano\ORM\SchemaInterface;
use Arcano\Schema\Compiler;
use Composer\InstalledVersions;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\Database\ArcanoSchemaCompiler;
use Nimbus\Database\ArcanoServiceProvider;
use Nimbus\Tests\Fixtures\Arcano\Author;
use Nimbus\Tests\Fixtures\Arcano\Post;
use Nimbus\Tests\Fixtures\PublishedMigrations\AddWidgetColorMigration;
use Nimbus\Tests\Fixtures\PublishedMigrations\CreateGadgetsMigration;
use Nimbus\Tests\Fixtures\PublishedMigrations\CreateWidgetsMigration;
use Nimbus\App;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ArcanoSchemaCompiler::class)]
#[CoversClass(ArcanoMigrationManager::class)]
#[CoversClass(ArcanoServiceProvider::class)]
final class ArcanoSchemaTest extends TestCase
{
    private const ENTITIES = __DIR__ . '/../Fixtures/Arcano';

    private string $directory = '';

    protected function setUp(): void
    {
        if (!class_exists(Compiler::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        $this->directory = sys_get_temp_dir() . '/arcano-schema-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/migrations', 0775, true);
        $database = $this->databases()->database();
        foreach (['posts', 'authors', 'migrations'] as $table) {
            $database->execute('DROP TABLE IF EXISTS ' . $table);
        }
    }

    protected function tearDown(): void
    {
        if ($this->directory === '' || !is_dir($this->directory)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->directory);
    }

    public function testItCompilesAttributeEntitiesIntoACachedSchema(): void
    {
        $cache = $this->directory . '/cache/schema.php';
        $databases = $this->databases();
        $schema = (new ArcanoSchemaCompiler(self::ENTITIES, $cache, refresh: false))->schema($databases->manager());

        self::assertSame(Author::class, $schema['author'][SchemaInterface::ENTITY]);
        self::assertSame('authors', $schema['author'][SchemaInterface::TABLE]);
        self::assertSame('posts', $schema['post'][SchemaInterface::TABLE]);
        $authorRelations = $schema['author'][SchemaInterface::RELATIONS];
        $postRelations = $schema['post'][SchemaInterface::RELATIONS];
        self::assertIsArray($authorRelations);
        self::assertIsArray($postRelations);
        self::assertArrayHasKey('posts', $authorRelations);
        self::assertArrayHasKey('author', $postRelations);
        self::assertFileExists($cache);
        self::assertSame($schema, require $cache);
        // The second line names the installed versions of the packages that generate it.
        $header = explode("\n", (string) file_get_contents($cache))[1];
        self::assertMatchesRegularExpression('~^// arcano-schema pushinbr/arcano@\S+ pushinbr/nimbus@\S+$~', $header);
        // Taken from Composer, not a constant: a fingerprint that never changes would keep any cache.
        $arcano = InstalledVersions::getReference('pushinbr/arcano') ?? InstalledVersions::getPrettyVersion('pushinbr/arcano');
        self::assertIsString($arcano);
        self::assertStringContainsString(' pushinbr/arcano@' . $arcano . ' ', $header);

        // Without refresh the cache is trusted as it is, even older than every entity file:
        // the entities are not looked at.
        file_put_contents($cache, "<?php\n{$header}\n\nreturn ['cached' => []];\n");
        touch($cache, 1);
        clearstatcache();
        self::assertSame(['cached' => []], (new ArcanoSchemaCompiler(self::ENTITIES, $cache, refresh: false))->schema($databases->manager()));

        // Other versions of arcano or nimbus may generate another schema: rebuilt, refresh or not.
        foreach ([true, false] as $refresh) {
            file_put_contents($cache, "<?php\n// arcano-schema pushinbr/arcano@0000000 pushinbr/nimbus@0000000\n\nreturn ['cached' => []];\n");
            self::assertSame($schema, (new ArcanoSchemaCompiler(self::ENTITIES, $cache, refresh: $refresh))->schema($databases->manager()));
            self::assertSame($header, explode("\n", (string) file_get_contents($cache))[1]);
        }

        // So is a cache written before the versions were recorded (nimbus 0.8.4 and older).
        file_put_contents($cache, "<?php\n\nreturn ['cached' => []];\n");
        self::assertSame($schema, (new ArcanoSchemaCompiler(self::ENTITIES, $cache, refresh: false))->schema($databases->manager()));
        self::assertSame($header, explode("\n", (string) file_get_contents($cache))[1]);

        // A cache directory that refuses writes (an image built with another vendor/) gets the
        // schema compiled now, a warning in the log and no failure.
        file_put_contents($cache, "<?php\n// arcano-schema pushinbr/arcano@0000000 pushinbr/nimbus@0000000\n\nreturn ['cached' => []];\n");
        chmod(dirname($cache), 0555);
        $log = ini_set('error_log', $this->directory . '/error.log');
        try {
            // Root writes anyway: then there is no read-only directory to test.
            if (!is_writable(dirname($cache))) {
                self::assertSame($schema, (new ArcanoSchemaCompiler(self::ENTITIES, $cache, refresh: false))->schema($databases->manager()));
                self::assertStringContainsString('the Arcano schema was compiled but not cached', (string) file_get_contents($this->directory . '/error.log'));
                self::assertSame([], glob(dirname($cache) . '/.arcano-schema*') ?: []);
            }
        } finally {
            ini_set('error_log', $log === false ? '' : $log);
            chmod(dirname($cache), 0775);
        }

        // With refresh, entity files newer than the cache rebuild it.
        file_put_contents($cache, "<?php\n{$header}\n\nreturn ['cached' => []];\n");
        touch($cache, 1);
        clearstatcache();
        $rebuilt = (new ArcanoSchemaCompiler(self::ENTITIES, $cache))->schema($databases->manager());
        self::assertSame($schema, $rebuilt);
        $databases->releaseCurrent();
    }

    public function testMigrationsAreGeneratedFromEntitiesRunAndRolledBack(): void
    {
        $databases = $this->databases();
        $migrations = new ArcanoMigrationManager(
            $databases,
            $this->directory . '/migrations',
            entities: new ArcanoSchemaCompiler(self::ENTITIES),
        );

        $files = $migrations->generate();
        self::assertCount(1, $files);
        self::assertStringContainsString("table('authors')", (string) file_get_contents($files[0]));

        $executed = $migrations->migrate();
        self::assertCount(1, $executed);
        self::assertTrue($databases->database()->hasTable('authors'));
        self::assertTrue($databases->database()->hasTable('posts'));
        self::assertNotNull($migrations->status()[0]['executed_at']);
        self::assertSame([], $migrations->generate(), 'The database matches the entities.');
        self::assertSame([], $migrations->migrate());

        self::assertSame($executed, $migrations->rollback());
        self::assertFalse($databases->database()->hasTable('authors'));
        self::assertNull($migrations->status()[0]['executed_at']);
        $databases->releaseCurrent();
    }

    public function testMigrationsPublishedInTheSameSecondRunInPublicationOrder(): void
    {
        $databases = $this->databases();
        foreach (['widgets', 'gadgets'] as $table) {
            $databases->database()->execute('DROP TABLE IF EXISTS ' . $table);
        }
        $migrations = new ArcanoMigrationManager($databases, $this->directory . '/migrations');

        // Start early in a second so the files share a timestamp: then only their number orders
        // them. By name, `add_gadgets` and `add_widget_color` come before `create_widgets`.
        while (microtime(true) - floor(microtime(true)) > 0.5) {
            usleep(50_000);
        }
        $files = [
            $migrations->publish('create_widgets', CreateWidgetsMigration::class),
            $migrations->publish('add_widget_color', AddWidgetColorMigration::class),
            $migrations->publish('add_gadgets', CreateGadgetsMigration::class),
        ];
        self::assertNull($migrations->publish('create_widgets', CreateWidgetsMigration::class), 'Published once.');

        $names = array_map(static fn (?string $file): string => basename((string) $file), $files);
        self::assertCount(1, array_unique(array_map(static fn (string $name): string => substr($name, 0, 15), $names)), 'Same second.');
        self::assertSame(['0', '1', '2'], array_map(static fn (string $name): string => explode('_', $name)[1], $names));

        self::assertSame(['create_widgets', 'add_widget_color', 'add_gadgets'], $migrations->migrate());
        self::assertTrue($databases->database()->table('widgets')->hasColumn('color'));
        foreach (['widgets', 'gadgets'] as $table) {
            $databases->database()->execute('DROP TABLE ' . $table);
        }
        $databases->releaseCurrent();
    }

    public function testGeneratingWithPendingMigrationsFails(): void
    {
        $migrations = new ArcanoMigrationManager(
            $this->databases(),
            $this->directory . '/migrations',
            entities: new ArcanoSchemaCompiler(self::ENTITIES),
        );
        $migrations->generate();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Run the pending migration');
        $migrations->generate();
    }

    /** Board #1303: without `migrations:`, the error says which argument is missing. */
    public function testWithoutAMigrationDirectoryTheErrorNamesTheMissingArgument(): void
    {
        $app = new App(discoverPackages: false);
        $app->provider(new ArcanoServiceProvider(ArcanoTestDatabase::config($this->directory . '/app.sqlite'), []));
        $app->boot();

        self::assertFalse($app->container()->has(ArcanoMigrationManager::class), 'Nothing is bound: RefreshDatabase and migrate skip or explain it.');
        try {
            $app->container()->get(ArcanoMigrationManager::class);
            self::fail('The manager needs a migration directory.');
        } catch (\RuntimeException $error) {
            self::assertSame(
                'Unable to resolve parameter $directory for ' . ArcanoMigrationManager::class . "::__construct(): it needs the application's migration directory: pass migrations: to ArcanoServiceProvider in bootstrap/app.php, as in new ArcanoServiceProvider(DatabaseConfig::fromEnvironment(), [], migrations: dirname(__DIR__) . '/database/migrations').",
                $error->getMessage(),
            );
        }
    }

    public function testTheServiceProviderServesEntitiesAndMigrations(): void
    {
        $app = new App(discoverPackages: false);
        $app->provider(new ArcanoServiceProvider(
            ArcanoTestDatabase::config($this->directory . '/app.sqlite'),
            new ArcanoSchemaCompiler(self::ENTITIES, $this->directory . '/cache/schema.php'),
            $this->directory . '/migrations',
        ));
        $app->boot();
        $migrations = $app->container()->get(ArcanoMigrationManager::class);
        $arcano = $app->container()->get(ArcanoManager::class);
        self::assertInstanceOf(ArcanoMigrationManager::class, $migrations);
        self::assertInstanceOf(ArcanoManager::class, $arcano);
        $migrations->generate();
        $migrations->migrate();

        $author = new Author();
        $author->name = 'Ada';
        foreach (['First', 'Second'] as $title) {
            $post = new Post();
            $post->title = $title;
            $author->posts[] = $post;
        }
        $arcano->entityManager()->persist($author)->run();
        $arcano->releaseCurrentRequest();
        self::assertNotNull($author->id);

        $loaded = $arcano->select(Author::class)->load('posts')->wherePK($author->id)->fetchOne();
        self::assertInstanceOf(Author::class, $loaded);
        self::assertNotSame($author, $loaded);
        self::assertSame(['First', 'Second'], array_map(static fn (Post $post): string => $post->title, $loaded->posts));
        $post = $arcano->repository(Post::class)->findOne(['title' => 'Second']);
        self::assertInstanceOf(Post::class, $post);
        self::assertSame($loaded, $post->author);
        $arcano->releaseCurrentRequest();
    }

    private function databases(): ArcanoDatabaseProvider
    {
        return new ArcanoDatabaseProvider(ArcanoTestDatabase::config($this->directory . '/app.sqlite'));
    }
}
