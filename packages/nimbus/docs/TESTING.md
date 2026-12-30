# In-memory testing

Part of the [Nimbus documentation](../README.md).

`Nimbus\Testing\TestCase` (PHPUnit) builds and boots a fresh application per test and sends
requests to it in memory:

```php
use Nimbus\Testing\RefreshDatabase;
use Nimbus\Testing\TestCase;

final class ProductTest extends TestCase
{
    use RefreshDatabase;

    protected function createApplication(): App
    {
        $app = new App(discoverPackages: false);
        $app->provider(new ArcanoServiceProvider($config, $entities, migrations: $migrations));
        $app->routes(dirname(__DIR__) . '/routes.php');
        return $app;
    }

    public function testListsProducts(): void
    {
        ProductFactory::new()->count(3)->sequence(['name' => 'Keyboard'], ['name' => 'Mouse'])->create();

        $this->getJson('/products')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.name', 'Keyboard')
            ->assertJsonStructure(['data' => ['*' => ['id', 'name']]]);

        $this->actingAs($user)
            ->postJson('/products', ['name' => ''])
            ->assertUnprocessableEntity()
            ->assertJsonValidationErrors(['name' => 'required']);

        $this->assertDatabaseCount('products', 3);
        $this->assertDatabaseHas(Product::class, ['name' => 'Mouse']);
    }
}
```

- Requests: `getJson`, `postJson`, `putJson`, `patchJson`, `deleteJson`, `json($method, ...)` and
  `get`; `withHeaders()`, `withHeader()` and `withToken()` apply to the following requests.
- `actingAs($principal)` binds an `Authenticator` returning the principal, so routes with
  `auth()`/`can()` and `AuthenticateMiddleware` resolved through the container see it.
- Responses: `assertOk`, `assertCreated`, `assertNoContent`, `assertStatus`, `assertNotFound`,
  `assertUnauthorized`, `assertForbidden`, `assertUnprocessableEntity`, `assertHeader`,
  `assertHeaderMissing`, `assertJson` (subset), `assertExactJson`, `assertJsonPath` (value or
  closure), `assertJsonMissingPath`, `assertJsonCount`, `assertJsonStructure` (`*` for lists),
  `assertJsonValidationErrors` and `assertJsonMissingValidationErrors` (the 422 Problem Details
  `errors` member), `json($path)` and `dump()`. Failures are PHPUnit assertion failures.
- `RefreshDatabase` runs the pending migrations, then opens a transaction that every request of the
  test shares and that is rolled back when the test ends. A request that leaves its own transaction
  open loses only its writes, as in production.
- `assertDatabaseHas`, `assertDatabaseMissing` and `assertDatabaseCount` take a table or an entity
  class.

Without the base class, `TestClient` offers the same requests over any `App`:

```php
(new TestClient($app))
    ->withToken($token)
    ->postJson('/login', ['email' => 'dev@example.com'])
    ->assertSuccessful()
    ->assertJsonPath('data.status', 1);
```

## Fakes

The `Nimbus\Testing` facades bind recording fakes into the test's application (fake before the
services that receive them are resolved); `TestCase` also offers them as `fakeQueue()`,
`fakeEvents()`, `fakeMail()`, `fakeStorage()` and `fakeHttp()` (`fakeBroadcasts()` comes
with the `FakesBroadcasts` trait of `pushinbr/nimbus-broadcasting`).

```php
use Nimbus\Http\Client\Http;
use Nimbus\Testing\{Broadcast, Event, Mail, Queue, Storage};

Queue::fake();
Event::fake([OrderShipped::class]);          // other events still reach their listeners
Mail::fake();
Storage::fake('invoices');
$http = Http::fake([
    'erp.example.com/*' => ['status' => 'synced'],
    'flaky.example.com/*' => Http::sequence()->pushStatus(503)->push(['ok' => true]),
]);

$this->postJson('/orders', $payload)->assertCreated();

Queue::assertPushed(SyncOrder::class, fn (SyncOrder $job) => $job->orderId === 12);
Queue::assertListenerQueued(SendShipmentEmail::class);
Event::assertDispatched(OrderShipped::class, 1);
Mail::assertSentTo('ana@example.com', 'Order 12');
Storage::disk('invoices')->assertExists('12.pdf');
$http->assertSent(fn (OutgoingRequest $request) => $request->hasHeader('authorization'));
Broadcast::fake(); // then Broadcast::assertBroadcast('order.status', 'private-orders.12')
```

`Queue::fake()` replaces the `JobDispatcher`, `Event::fake()` the `EventDispatcher`,
`Mail::fake()` the symfony/mailer `TransportInterface` and `Mail\Mailer` (send mail with
`$mailer->to($address)->send(MailMessage::make()->...)` or a Symfony `Email`), `Storage::fake()`
the disk (an empty temporary local disk that signs `temporaryUrl()` and `temporaryUploadUrl()`
like the real one when the storage routes are served, so the test can follow the link with the
client) and `Http::fake()` the transport of the `Http` facade
(`preventStrayRequests()` rejects unmatched URLs). Faked disks and the facades are reset after
each test.

## Factories and seeders

Factories build Arcano entities with [Faker](https://fakerphp.org) (`composer require --dev
fakerphp/faker`). Attributes named like constructor parameters go to the constructor; the rest are
set as properties.

```php
/** @extends Factory<Product> */
final class ProductFactory extends Factory
{
    protected string $model = Product::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->words(2, true),
            'priceInCents' => $this->faker->numberBetween(100, 100_000),
            'category' => CategoryFactory::new(), // made, then persisted by cascade
        ];
    }

    public function archived(): self
    {
        return $this->state(['status' => ProductStatus::Archived]);
    }
}

ProductFactory::new()->makeOne();                      // unsaved
ProductFactory::new()->count(10)->archived()->create(); // persisted in one unit of work
ProductFactory::new()->state(fn (array $a) => ['name' => strtoupper($a['name'])])->raw();
```

`count()`, `state()`, `sequence()`, `afterMaking()` and `afterCreating()` return copies;
`make()`/`create()` return one entity, or a list after `count()` (`makeOne`, `makeMany`,
`createOne`, `createMany` are typed). `create()` persists through the manager set with
`Factory::useManager()`, which `TestCase` and `SeederRunner` set; `Factory::useFaker()` changes
the locale or seed.

Seeders define `run()`, resolved through the container, and chain others with `call()`:

```php
final class DatabaseSeeder extends Seeder
{
    public function run(ArcanoManager $arcano): void
    {
        $this->call([CategorySeeder::class, ProductSeeder::class]);
    }
}

(new SeederRunner($app))->run(DatabaseSeeder::class); // or $this->seed(...) in a TestCase
```
