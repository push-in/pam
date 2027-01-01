<?php

declare(strict_types=1);

namespace Nimbus\Tests\Search;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\Schema;
use Nimbus\App;
use Nimbus\Console\Kernel;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Jobs\MemoryJobDispatcher;
use Nimbus\Search\Engines\DatabaseEngine;
use Nimbus\Search\Jobs\SyncSearchDocument;
use Nimbus\Search\Search;
use Nimbus\Search\SearchEngine;
use Nimbus\Search\SearchHits;
use Nimbus\Search\SearchIndex;
use Nimbus\Search\SearchManager;
use Nimbus\Search\SearchObserver;
use Nimbus\Search\SearchQuery;
use Nimbus\Search\SearchServiceProvider;
use Nimbus\Tests\Database\ArcanoTestDatabase;
use Nimbus\Tests\Search\Fixtures\Note;
use Nimbus\Tests\Search\Fixtures\Product;
use Nimbus\Tests\Search\Fixtures\RecordingEngine;
use Pam\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabaseEngine::class)]
#[CoversClass(Search::class)]
#[CoversClass(SearchIndex::class)]
#[CoversClass(SearchManager::class)]
#[CoversClass(SearchObserver::class)]
#[CoversClass(SearchQuery::class)]
#[CoversClass(SearchServiceProvider::class)]
#[CoversClass(SyncSearchDocument::class)]
final class SearchTest extends TestCase
{
    private string $directory;

    private ArcanoDatabaseProvider $databases;

    private ArcanoManager $arcano;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/nimbus-search-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o777, true);
        $this->databases = new ArcanoDatabaseProvider(ArcanoTestDatabase::config($this->directory . '/search.sqlite'));
        $this->arcano = new ArcanoManager($this->databases, [
            Product::class => self::role('product', 'products'),
            Note::class => self::role('note', 'notes'),
        ], new Container());
        $id = match (ArcanoTestDatabase::driver()) {
            'pgsql' => 'id SERIAL PRIMARY KEY',
            'mysql' => 'id INTEGER PRIMARY KEY AUTO_INCREMENT',
            'sqlsrv' => 'id INTEGER IDENTITY PRIMARY KEY',
            default => 'id INTEGER PRIMARY KEY AUTOINCREMENT',
        };
        $text = ArcanoTestDatabase::driver() === 'sqlsrv' ? 'NVARCHAR(400)' : 'VARCHAR(400)';
        foreach (['products', 'notes'] as $table) {
            $this->arcano->database()->execute("DROP TABLE IF EXISTS {$table}");
            $this->arcano->database()->execute("CREATE TABLE {$table} ({$id}, name {$text} NOT NULL, description {$text} NOT NULL, status {$text} NOT NULL)");
        }
    }

    protected function tearDown(): void
    {
        Search::setDefault(null);
        $this->arcano->database()->execute('DROP TABLE IF EXISTS products');
        $this->arcano->database()->execute('DROP TABLE IF EXISTS notes');
        $this->databases->releaseCurrent();
        $this->databases->disconnectIdle();
        @unlink($this->directory . '/search.sqlite');
        @rmdir($this->directory);
    }

    public function testTheDatabaseDriverSearchesFiltersAndPaginatesWithoutAServer(): void
    {
        $search = new SearchManager(new DatabaseEngine($this->arcano), $this->arcano);
        $this->products([
            ['Red shoes', 'Leather', 'active'],
            ['Blue shoes', 'Canvas', 'archived'],
            ['Red hat', 'Wool, 100% shoes-free', 'active'],
            ['Green shoes', 'Suede', 'active'],
            ['Socks', 'Cotton', 'active'],
        ]);

        $names = static fn (array $products): array => array_map(static fn (Product $product): string => $product->name, $products);
        self::assertSame(['Red shoes', 'Blue shoes', 'Red hat', 'Green shoes'], $names(Search::query(Product::class, 'shoes', $search)->get()));
        self::assertSame(['Red shoes', 'Red hat', 'Green shoes'], $names(Search::query(Product::class, 'SHOES', $search)->where('status', 'active')->get()));
        self::assertSame(['Red hat'], $names(Search::query(Product::class, '100%', $search)->get()), '% is a literal, not a wildcard');
        self::assertSame([], Search::query(Product::class, '_', $search)->get(), '_ is a literal, not a wildcard');
        self::assertSame([], Search::query(Product::class, '!', $search)->get(), 'the escape character is a literal too');
        self::assertSame([], Search::query(Product::class, '\\', $search)->get(), 'so is a backslash');

        $page = Search::query(Product::class, 'shoes', $search)->paginate(2, new Request('GET', '/products', ['page' => '2', 'q' => 'shoes'], [], ''));
        self::assertSame(['Red hat', 'Green shoes'], $names($page->items));
        self::assertSame(['current_page' => 2, 'per_page' => 2, 'last_page' => 2, 'total' => 4], $page->meta);
        self::assertSame('/products?page=1&q=shoes', $page->links['prev']);
        self::assertNull($page->links['next']);
    }

    public function testAWildcardQueryOnTheDatabaseDriverIsFilteredAndPagedBySqlNotInMemory(): void
    {
        $database = $this->arcano->database();
        $database->transaction(static function () use ($database): void {
            for ($row = 1; $row <= 20_000; ++$row) {
                $name = match ($row % 5_000) {
                    0 => "Item_{$row} 100%",
                    1 => "Item!{$row} [a]",
                    2 => "Item\\{$row}",
                    default => "Item {$row}",
                };
                $database->insert('products')->values(['name' => $name, 'description' => str_repeat('x', 200), 'status' => 'active'])->run();
            }
        });
        $search = new SearchManager(new DatabaseEngine($this->arcano), $this->arcano);
        $names = static fn (array $products): array => array_map(static fn (Product $product): string => $product->name, $products);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $underscore = Search::query(Product::class, '_', $search)->paginate(2, new Request('GET', '/products', ['page' => '2'], [], ''));
        $percent = Search::query(Product::class, '%', $search)->get();
        $escape = Search::query(Product::class, '!', $search)->get();
        $bracket = Search::query(Product::class, '[a]', $search)->get();
        $backslash = Search::query(Product::class, '\\', $search)->get();
        $none = Search::query(Product::class, '_%!', $search)->get();

        // The rows that only match with the wildcards widened are never loaded.
        self::assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame(['Item_15000 100%', 'Item_20000 100%'], $names($underscore->items));
        self::assertSame(4, $underscore->meta['total']);
        self::assertCount(4, $percent);
        self::assertSame(['Item!1 [a]', 'Item!5001 [a]', 'Item!10001 [a]', 'Item!15001 [a]'], $names($escape));
        self::assertSame($names($escape), $names($bracket));
        self::assertSame(['Item\\2', 'Item\\5002', 'Item\\10002', 'Item\\15002'], $names($backslash));
        self::assertSame([], $none);
    }

    public function testOnlyFilterableFieldsCanBeFilteredAndOnlySearchableClassesQueried(): void
    {
        $search = new SearchManager(new DatabaseEngine($this->arcano), $this->arcano);

        try {
            Search::query(Product::class, 'x', $search)->where('name', 'x');
            self::fail('a field outside filterable must be refused');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('name is not a filterable field', $error->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        Search::query(Note::class, 'x', $search);
    }

    public function testWritesReachTheIndexOnlyAfterTheyAreCommitted(): void
    {
        $engine = $this->recordingEngine();
        $this->arcano->observe(new SearchObserver(new SearchManager($engine, $this->arcano)));

        $product = $this->product('Red shoes', 'Leather');
        self::assertSame(['index:1@0'], $engine->calls, 'outside a transaction: right after the write');
        self::assertSame(['id' => 1, 'name' => 'Red shoes', 'description' => 'Leather', 'status' => 'active'], $engine->documents['products']['1']);

        $this->arcano->transaction(function () use ($product): void {
            $product->name = 'Crimson shoes';
            $this->arcano->entityManager()->persist($product)->run();
            $this->product('Blue shoes', 'Canvas');
        });
        self::assertSame(['index:1@0', 'index:1@0', 'index:2@0'], $engine->calls, 'inside a transaction: after the commit');
        self::assertSame('Crimson shoes', $engine->documents['products']['1']['name']);

        $this->arcano->entityManager()->delete($product)->run();
        self::assertSame('delete:1@0', $engine->calls[3]);
        self::assertArrayNotHasKey('1', $engine->documents['products']);

        $note = new Note();
        $note->name = 'not searchable';
        $this->arcano->entityManager()->persist($note)->run();
        self::assertCount(4, $engine->calls, 'an entity without #[Searchable] is never indexed');
    }

    public function testARolledBackTransactionIndexesNothing(): void
    {
        $engine = $this->recordingEngine();
        $this->arcano->observe(new SearchObserver(new SearchManager($engine, $this->arcano)));

        try {
            $this->arcano->transaction(function (): void {
                $this->product('Red shoes', 'Leather');

                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
        }

        self::assertSame([], $engine->calls);
        self::assertSame(0, $this->arcano->database()->table('products')->count());
    }

    public function testWithAQueueTheCommittedWriteBecomesAJobThatReadsTheRowWhenItRuns(): void
    {
        $engine = $this->recordingEngine();
        $jobs = new MemoryJobDispatcher();
        $search = new SearchManager($engine, $this->arcano, $jobs);
        $this->arcano->observe(new SearchObserver($search));

        try {
            $this->arcano->transaction(function (): void {
                $this->product('Rolled back', 'x');

                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
        }
        self::assertSame([], $jobs->pending(), 'a rolled-back write queues nothing');

        $product = $this->arcano->transaction(fn (): Product => $this->product('Red shoes', 'Leather'));
        $pending = $jobs->pending();
        self::assertCount(1, $pending);
        $job = SyncSearchDocument::fromJobPayload($pending[0]->job->toJobPayload());
        self::assertSame([], $engine->calls, 'nothing is indexed in the request');

        $product->name = 'Crimson shoes';
        $this->arcano->entityManager()->persist($product)->run();
        $job->handle($search);
        self::assertSame('Crimson shoes', $engine->documents['products'][(string) $product->id]['name'], 'the job reads the row when it runs');

        $this->arcano->database()->table('products')->delete(['id' => $product->id])->run();
        $job->handle($search);
        self::assertArrayNotHasKey((string) $product->id, $engine->documents['products'], 'a row gone by then is removed');
    }

    public function testImportSendsTenThousandEntitiesInBatchesWithFlatMemory(): void
    {
        $database = $this->arcano->database();
        $database->transaction(static function () use ($database): void {
            for ($row = 1; $row <= 10_000; ++$row) {
                $database->insert('products')->values(['name' => "Product {$row}", 'description' => str_repeat('x', 200), 'status' => 'active'])->run();
            }
        });
        $engine = new class () implements SearchEngine {
            /** @var list<int> */
            public array $batches = [];

            public int|string|null $last = null;

            public function index(SearchIndex $index, array $documents): void
            {
                $this->batches[] = \count($documents);
                $this->last = $documents === [] ? $this->last : $documents[\count($documents) - 1]['id'];
            }

            public function delete(SearchIndex $index, array $ids): void
            {
            }

            public function search(SearchIndex $index, string $query, array $filters, int $offset, int $limit): SearchHits
            {
                return new SearchHits([], 0);
            }

            public function flush(SearchIndex $index): void
            {
            }
        };
        $search = new SearchManager($engine, $this->arcano);
        $index = $search->indexOf(Product::class);
        self::assertNotNull($index);
        $memory = [];

        $imported = $search->import($index, 500, static function () use (&$memory): void {
            $memory[] = memory_get_usage();
        });

        self::assertSame(10_000, $imported);
        self::assertSame(array_fill(0, 20, 500) + [20 => 0], $engine->batches);
        self::assertSame(10_000, $engine->last);
        // After the first batch warms the caches, the heap is cleared each time: no growth.
        $growth = max(\array_slice($memory, 1)) - $memory[1];
        fwrite(STDERR, \sprintf("\nimport of 10000: memory after batch 1 %.2f MB, peak growth over batches 2-20 %.3f MB\n", $memory[1] / 1048576, $growth / 1048576));
        self::assertLessThan(512 * 1024, $growth);
    }

    public function testTheProviderWiresTheObserverTheDefaultManagerAndTheCommands(): void
    {
        $app = new App(discoverPackages: false);
        $app->container()->instance(ArcanoManager::class, $this->arcano);
        $engine = $this->recordingEngine();
        $app->container()->instance(SearchEngine::class, $engine);
        $app->provider(new SearchServiceProvider());
        $app->boot();

        $this->product('Red shoes', 'Leather');
        $this->product('Blue shoes', 'Canvas');
        self::assertSame(['index:1@0', 'index:2@0'], $engine->calls);
        self::assertCount(2, Search::query(Product::class, 'shoes')->get());

        $engine->documents = [];
        $console = new Kernel($app, sys_get_temp_dir());
        self::assertSame(0, $console->call('search:import', ['entity' => Product::class, '--batch' => '1']));
        self::assertStringContainsString('Imported 2 into the products index.', $console->output());
        self::assertCount(2, $engine->documents['products']);
        self::assertSame(0, $console->call('search:flush', ['entity' => Product::class]));
        self::assertSame([], $engine->documents['products']);
        self::assertSame(1, $console->call('search:import', ['entity' => Note::class]));
        self::assertStringContainsString('is not a #[Searchable] entity class', $console->output());
        self::assertSame(2, $console->call('search:import', ['entity' => Product::class, '--batch' => '0']));
    }

    public function testAJobPayloadThatNamesNoClassIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SyncSearchDocument::fromJobPayload(['entity' => '../../etc/passwd', 'id' => 1]);
    }

    private function recordingEngine(): RecordingEngine
    {
        return new RecordingEngine(fn (): int => $this->arcano->database()->getDriver()->getTransactionLevel());
    }

    /** @param list<array{string, string, string}> $rows */
    private function products(array $rows): void
    {
        foreach ($rows as [$name, $description, $status]) {
            $this->product($name, $description, $status);
        }
    }

    private function product(string $name, string $description, string $status = 'active'): Product
    {
        $product = new Product();
        $product->name = $name;
        $product->description = $description;
        $product->status = $status;
        $this->arcano->entityManager()->persist($product)->run();

        return $product;
    }

    /** @return array<int, mixed> */
    private static function role(string $role, string $table): array
    {
        return [
            Schema::ROLE => $role,
            Schema::MAPPER => Mapper::class,
            Schema::DATABASE => 'default',
            Schema::TABLE => $table,
            Schema::PRIMARY_KEY => 'id',
            Schema::COLUMNS => ['id', 'name', 'description', 'status'],
            Schema::TYPECAST => ['id' => 'int'],
            Schema::SCHEMA => [],
            Schema::RELATIONS => [],
        ];
    }
}
