<?php

declare(strict_types=1);

namespace Nimbus\Tests\Search;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\Schema;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Http\Client\Http;
use Nimbus\Http\Client\OutgoingRequest;
use Nimbus\Search\Engines\MeilisearchEngine;
use Nimbus\Search\Search;
use Nimbus\Search\SearchManager;
use Nimbus\Search\Support\NetworkException;
use Nimbus\Search\Support\NimbusPsr18Client;
use Nimbus\Tests\Database\ArcanoTestDatabase;
use Nimbus\Tests\Search\Fixtures\Product;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The Meilisearch driver against recorded answers of the Meilisearch HTTP API (v1), through
 * the Nimbus HTTP client fake. The CI job of the package also runs it against a real server.
 */
#[CoversClass(MeilisearchEngine::class)]
#[CoversClass(NimbusPsr18Client::class)]
#[CoversClass(NetworkException::class)]
final class MeilisearchEngineTest extends TestCase
{
    private const string TASK = '{"taskUid":7,"indexUid":"products","status":"enqueued","type":"documentAdditionOrUpdate","enqueuedAt":"2026-12-27T21:00:00Z"}';

    private const array JSON = ['content-type' => 'application/json'];

    private string $directory;

    private ArcanoDatabaseProvider $databases;

    private ArcanoManager $arcano;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/nimbus-search-meili-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o777, true);
        $this->databases = new ArcanoDatabaseProvider(ArcanoTestDatabase::config($this->directory . '/search.sqlite'));
        $this->arcano = new ArcanoManager($this->databases, [Product::class => [
            Schema::ROLE => 'product',
            Schema::MAPPER => Mapper::class,
            Schema::DATABASE => 'default',
            Schema::TABLE => 'products',
            Schema::PRIMARY_KEY => 'id',
            Schema::COLUMNS => ['id', 'name', 'description', 'status'],
            Schema::TYPECAST => ['id' => 'int'],
            Schema::SCHEMA => [],
            Schema::RELATIONS => [],
        ]], new Container());
        $this->arcano->database()->execute('DROP TABLE IF EXISTS products');
        $this->arcano->database()->execute('CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT NOT NULL, status TEXT NOT NULL)');
    }

    protected function tearDown(): void
    {
        Http::swap(null);
        $this->arcano->database()->execute('DROP TABLE IF EXISTS products');
        $this->databases->releaseCurrent();
        $this->databases->disconnectIdle();
        @unlink($this->directory . '/search.sqlite');
        @rmdir($this->directory);
    }

    public function testWritesSetTheIndexSettingsOnceThenSendDocumentsAndDeletes(): void
    {
        $http = Http::fake([
            'http://meili.test/indexes/products/settings' => Http::response(self::TASK, 202, self::JSON),
            'http://meili.test/indexes/products/documents*' => Http::response(self::TASK, 202, self::JSON),
        ])->preventStrayRequests();
        $search = new SearchManager(MeilisearchEngine::connect('http://meili.test', 'master-key'), $this->arcano);
        $index = $search->indexOf(Product::class);
        self::assertNotNull($index);

        $search->engine()->index($index, [['id' => 1, 'name' => 'Red shoes', 'description' => 'Leather', 'status' => 'active']]);
        $search->engine()->index($index, [['id' => 2, 'name' => 'Blue shoes', 'description' => 'Canvas', 'status' => 'archived']]);
        $search->engine()->delete($index, [2]);
        $search->engine()->flush($index);

        $sent = array_map(static fn (array $pair): OutgoingRequest => $pair[0], $http->recorded());
        self::assertSame([
            'PATCH http://meili.test/indexes/products/settings',
            'POST http://meili.test/indexes/products/documents?primaryKey=id',
            'POST http://meili.test/indexes/products/documents?primaryKey=id',
            'POST http://meili.test/indexes/products/documents/delete-batch',
            'DELETE http://meili.test/indexes/products/documents',
        ], array_map(static fn (OutgoingRequest $request): string => $request->method . ' ' . $request->url, $sent));
        self::assertSame(['searchableAttributes' => ['name', 'description'], 'filterableAttributes' => ['status']], json_decode($sent[0]->body, true));
        self::assertSame([['id' => 1, 'name' => 'Red shoes', 'description' => 'Leather', 'status' => 'active']], json_decode($sent[1]->body, true));
        self::assertSame([2], json_decode($sent[3]->body, true));
        foreach ($sent as $request) {
            self::assertSame('Bearer master-key', $request->header('authorization'));
        }
    }

    public function testSearchUsesPagesFiltersAndReturnsTheEntitiesInTheEnginesOrder(): void
    {
        foreach (['Red shoes', 'Blue shoes', 'Green shoes'] as $name) {
            $product = new Product();
            $product->name = $name;
            $this->arcano->entityManager()->persist($product)->run();
        }
        $http = Http::fake([
            'http://meili.test/indexes/products/search' => Http::response(
                '{"hits":[{"id":3},{"id":9},{"id":1}],"query":"shoes","processingTimeMs":1,"hitsPerPage":3,"page":2,"totalPages":3,"totalHits":8}',
                200,
                self::JSON,
            ),
        ])->preventStrayRequests();
        $search = new SearchManager(MeilisearchEngine::connect('http://meili.test'), $this->arcano);

        $found = Search::query(Product::class, 'shoes', $search)->where('status', 'say "hi" \\ there')->get(3, 3);

        self::assertSame(['Green shoes', 'Red shoes'], array_map(static fn (Product $product): string => $product->name, $found), 'id 9 is gone from the table: skipped');
        $request = $http->recorded()[0][0];
        self::assertSame([
            'q' => 'shoes',
            'attributesToRetrieve' => ['id'],
            'filter' => 'status = "say \\"hi\\" \\\\ there"',
            'page' => 2,
            'hitsPerPage' => 3,
        ], json_decode($request->body, true));
        self::assertNull($request->header('authorization'), 'no key, no Authorization header');
    }

    public function testFilterValuesOfEveryTypeAreWrittenAsMeilisearchLiterals(): void
    {
        self::assertSame(
            'a = "x" AND b = 3 AND c = 1.5 AND d = true AND e IS NULL',
            MeilisearchEngine::filter(['a' => 'x', 'b' => 3, 'c' => 1.5, 'd' => true, 'e' => null]),
        );
    }

    public function testAnUnreachableServerNamesTheHostButNeverTheKey(): void
    {
        Http::fake(['*' => Http::failedConnection('Could not connect to meili.test')]);
        $search = new SearchManager(MeilisearchEngine::connect('http://meili.test', 'secret-key-123'), $this->arcano);

        try {
            Search::query(Product::class, 'shoes', $search)->get();
            self::fail('an unreachable server must throw');
        } catch (\Throwable $error) {
            $messages = '';
            for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
                $messages .= $cause::class . ': ' . $cause->getMessage() . "\n";
            }
            self::assertStringContainsString('The search server meili.test could not be reached.', $messages);
            self::assertStringNotContainsString('secret-key-123', $messages);
        }
    }
}
