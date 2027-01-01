<?php

declare(strict_types=1);

// End-to-end fixture: a Nimbus app with Arcano on SQLite and the database search driver, served
// by the PAM runtime. tests/e2e/run.sh starts it and drives it over HTTP.

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\Schema;
use Nimbus\App;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\DatabaseConfig;
use Nimbus\Search\Search;
use Nimbus\Search\SearchServiceProvider;
use Nimbus\Tests\Search\Fixtures\Product;
use Pam\Http\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$file = (string) getenv('SEARCH_E2E_DATABASE');
$databases = new ArcanoDatabaseProvider(new DatabaseConfig('default', [
    'default' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => ''],
]));
$arcano = new ArcanoManager($databases, [Product::class => [
    Schema::ROLE => 'product',
    Schema::MAPPER => Mapper::class,
    Schema::DATABASE => 'default',
    Schema::TABLE => 'products',
    Schema::PRIMARY_KEY => 'id',
    Schema::COLUMNS => ['id', 'name', 'description', 'status'],
    Schema::TYPECAST => ['id' => 'int'],
    Schema::SCHEMA => [],
    Schema::RELATIONS => [],
]]);
$arcano->database()->execute('CREATE TABLE IF NOT EXISTS products (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT NOT NULL, status TEXT NOT NULL)');

$app = new App(false);
$app->container()->instance(ArcanoDatabaseProvider::class, $databases);
$app->container()->instance(ArcanoManager::class, $arcano);
$app->provider(new SearchServiceProvider());

$app->post('/products', static function (Request $request) use ($arcano): array {
    $input = $request->json();
    $product = new Product();
    $product->name = (string) ($input['name'] ?? '');
    $product->description = (string) ($input['description'] ?? '');
    $product->status = (string) ($input['status'] ?? 'active');
    $arcano->entityManager()->persist($product)->run();

    return ['id' => $product->id];
});
$app->get('/search', static function (Request $request): array {
    $query = Search::query(Product::class, (string) ($request->query()['q'] ?? ''));
    $status = $request->query()['status'] ?? null;
    if (is_string($status)) {
        $query->where('status', $status);
    }
    $page = $query->paginate(2, $request);

    return ['names' => array_map(static fn (Product $product): string => $product->name, $page->items), 'meta' => $page->meta];
});
$app->listen((int) (getenv('PAM_PORT') ?: 39491), '127.0.0.1');
