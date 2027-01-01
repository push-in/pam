<?php

declare(strict_types=1);

namespace Nimbus\Tests\Search;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\Schema;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Search\Engines\MeilisearchEngine;
use Nimbus\Search\Search;
use Nimbus\Search\SearchManager;
use Nimbus\Search\SearchObserver;
use Nimbus\Tests\Database\ArcanoTestDatabase;
use Nimbus\Tests\Search\Fixtures\Product;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real Meilisearch when NIMBUS_TEST_MEILISEARCH=http://host:port is set (and
 * NIMBUS_TEST_MEILISEARCH_KEY, if the server has a master key), inside the PAM runtime
 * (`pam vendor/bin/phpunit`), whose HTTP client the driver uses. Elsewhere it is skipped.
 */
#[CoversNothing]
final class MeilisearchServerTest extends TestCase
{
    private string $directory;

    private ArcanoDatabaseProvider $databases;

    private ArcanoManager $arcano;

    private SearchManager $search;

    protected function setUp(): void
    {
        $host = getenv('NIMBUS_TEST_MEILISEARCH');
        if (!\is_string($host) || $host === '') {
            self::markTestSkipped('Set NIMBUS_TEST_MEILISEARCH=http://host:port to run against Meilisearch.');
        }
        if (!\function_exists('pam_native_abi_version')) {
            self::markTestSkipped('Needs the HTTP client of the PAM runtime: run with pam vendor/bin/phpunit.');
        }
        $key = getenv('NIMBUS_TEST_MEILISEARCH_KEY');
        $this->directory = sys_get_temp_dir() . '/nimbus-search-server-' . bin2hex(random_bytes(6));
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
        $this->search = new SearchManager(MeilisearchEngine::connect($host, \is_string($key) && $key !== '' ? $key : null), $this->arcano);
        $index = $this->search->indexOf(Product::class);
        self::assertNotNull($index);
        $this->search->engine()->flush($index);
    }

    protected function tearDown(): void
    {
        if (!isset($this->arcano)) {
            return;
        }
        $this->arcano->database()->execute('DROP TABLE IF EXISTS products');
        $this->databases->releaseCurrent();
        $this->databases->disconnectIdle();
        @unlink($this->directory . '/search.sqlite');
        @rmdir($this->directory);
    }

    public function testCommittedWritesAreFoundFilteredAndRemoved(): void
    {
        $this->arcano->observe(new SearchObserver($this->search));
        $this->arcano->transaction(function (): void {
            foreach ([['Red running shoes', 'active'], ['Blue shoes', 'archived'], ['Wool socks', 'active']] as [$name, $status]) {
                $product = new Product();
                $product->name = $name;
                $product->description = 'Catalog item';
                $product->status = $status;
                $this->arcano->entityManager()->persist($product)->run();
            }
        });
        try {
            $this->arcano->transaction(function (): void {
                $product = new Product();
                $product->name = 'Rolled back shoes';
                $this->arcano->entityManager()->persist($product)->run();

                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
        }

        // Relevance between two equal matches is the engine's choice: compare as a set.
        $names = function (): array {
            $names = array_map(static fn (Product $product): string => $product->name, Search::query(Product::class, 'shoes', $this->search)->get());
            sort($names);

            return $names;
        };
        self::assertSame(['Blue shoes', 'Red running shoes'], $this->eventually($names, 2), 'the rolled-back product is never indexed');
        self::assertSame(
            ['Red running shoes'],
            array_map(static fn (Product $product): string => $product->name, Search::query(Product::class, 'shoes', $this->search)->where('status', 'active')->get()),
        );

        $blue = $this->arcano->select('product')->where('name', 'Blue shoes')->fetchOne();
        self::assertInstanceOf(Product::class, $blue);
        $this->arcano->entityManager()->delete($blue)->run();
        self::assertSame(['Red running shoes'], $this->eventually($names, 1));
    }

    /**
     * Meilisearch applies writes asynchronously: polls until the result has `$count` items.
     *
     * @param \Closure(): list<string> $probe
     * @return list<string>
     */
    private function eventually(\Closure $probe, int $count): array
    {
        $deadline = microtime(true) + 10;
        do {
            $result = $probe();
            if (\count($result) === $count) {
                return $result;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        return $result;
    }
}
