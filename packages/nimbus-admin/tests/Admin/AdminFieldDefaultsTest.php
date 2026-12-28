<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin;

use Nimbus\Admin\Admin;
use Nimbus\Admin\AdminController;
use Nimbus\Admin\AdminResource;
use Nimbus\Admin\EntityMetadata;
use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Auth\SessionAuthenticator;
use Nimbus\Database\ArcanoSchemaCompiler;
use Nimbus\Database\ArcanoServiceProvider;
use Nimbus\Database\DatabaseConfig;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Testing\RefreshDatabase;
use Nimbus\Testing\TestCase;
use Nimbus\Testing\TestClient;
use Nimbus\Tests\Admin\Fixtures\Arcano\Ticket;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A `NOT NULL` column with a default is optional in the meta and in the form: left blank, it
 * takes its default, on create and on update, instead of failing as required.
 */
#[CoversClass(AdminController::class)]
#[CoversClass(EntityMetadata::class)]
final class AdminFieldDefaultsTest extends TestCase
{
    use RefreshDatabase;

    public function testTheMetaMarksOnlyTheFieldsWithoutADefaultAsRequired(): void
    {
        $fields = $this->client()->getJson('/admin/api/meta')->assertOk()->json('resources.0.fields');
        self::assertIsArray($fields);
        $required = [];
        foreach ($fields as $field) {
            self::assertIsArray($field);
            $required[$field['name']] = $field['required'];
        }
        self::assertSame(
            ['id' => false, 'name' => true, 'price' => false, 'quantity' => false, 'capacity' => false, 'priority' => false, 'opensAt' => false, 'opensOn' => false, 'opensTime' => false, 'stock' => true],
            $required,
        );
    }

    public function testBlankOptionalFieldsTakeTheirDefault(): void
    {
        [$browser, $headers] = $this->browser();

        // Not sent, null and blank: the property's default, else the column's.
        $browser->postJson('/admin/api/resources/tickets', ['name' => 'Missing', 'stock' => 3], $headers)->assertCreated();
        $browser->postJson('/admin/api/resources/tickets', ['name' => 'Null', 'stock' => 3, 'price' => null, 'quantity' => null, 'capacity' => null, 'priority' => null], $headers)
            ->assertCreated();
        $id = $browser->postJson('/admin/api/resources/tickets', ['name' => 'Blank', 'stock' => 3, 'price' => '', 'quantity' => ' ', 'capacity' => '', 'priority' => ''], $headers)
            ->assertCreated()
            ->json('data.id');
        self::assertIsString($id);
        foreach (['Missing', 'Null', 'Blank'] as $name) {
            self::assertSame(['price' => 0, 'quantity' => 1, 'capacity' => 50, 'priority' => 'normal', 'stock' => 3], $this->stored($name), $name);
        }

        // A typed value is kept; cleared again on update, the field goes back to its default.
        $browser->putJson("/admin/api/resources/tickets/{$id}", ['name' => 'Blank', 'stock' => 4, 'price' => 990, 'quantity' => 2, 'capacity' => 10, 'priority' => 'high'], $headers)
            ->assertOk();
        self::assertSame(['price' => 990, 'quantity' => 2, 'capacity' => 10, 'priority' => 'high', 'stock' => 4], $this->stored('Blank'));
        $browser->putJson("/admin/api/resources/tickets/{$id}", ['name' => 'Blank', 'stock' => 4, 'price' => '', 'quantity' => '', 'capacity' => '', 'priority' => ''], $headers)
            ->assertOk();
        self::assertSame(['price' => 0, 'quantity' => 1, 'capacity' => 50, 'priority' => 'normal', 'stock' => 4], $this->stored('Blank'));

        // A PATCH writes only the fields it sends.
        $browser->patchJson("/admin/api/resources/tickets/{$id}", ['price' => 15], $headers)->assertOk();
        self::assertSame(['price' => 15, 'quantity' => 1, 'capacity' => 50, 'priority' => 'normal', 'stock' => 4], $this->stored('Blank'));
    }

    public function testBlankFieldsThatDefaultToTheTimeOfTheInsertTakeNow(): void
    {
        [$browser, $headers] = $this->browser();
        $before = new \DateTimeImmutable('-1 second');

        // Not sent, null and blank: a column `DEFAULT CURRENT_TIMESTAMP` (Arcano's DATETIME_NOW)
        // stands for now, in each field's zone, not for the text "CURRENT_TIMESTAMP".
        $browser->postJson('/admin/api/resources/tickets', ['name' => 'Missing', 'stock' => 1], $headers)->assertCreated();
        $browser->postJson('/admin/api/resources/tickets', ['name' => 'Null', 'stock' => 1, 'opensAt' => null, 'opensOn' => null, 'opensTime' => null], $headers)
            ->assertCreated();
        $id = $browser->postJson('/admin/api/resources/tickets', ['name' => 'Blank', 'stock' => 1, 'opensAt' => '', 'opensOn' => ' ', 'opensTime' => ''], $headers)
            ->assertCreated()
            ->json('data.id');
        self::assertIsString($id);
        $after = new \DateTimeImmutable('+1 second');
        // A date field's day is the connection's (UTC here), not the process's: the two
        // differ for part of every day wherever the process zone is not UTC.
        $connection = $this->arcano()->database()->getDriver()->getTimezone();
        $days = [$before->setTimezone($connection)->format('Y-m-d'), $after->setTimezone($connection)->format('Y-m-d')];
        foreach (['Missing', 'Null', 'Blank'] as $name) {
            $ticket = $this->ticket($name);
            self::assertGreaterThanOrEqual($before->getTimestamp(), $ticket->opensAt->getTimestamp(), $name);
            self::assertLessThanOrEqual($after->getTimestamp(), $ticket->opensAt->getTimestamp(), $name);
            self::assertContains($ticket->opensOn->format('Y-m-d'), $days, $name);
            self::assertMatchesRegularExpression('/^\d{2}:\d{2}:\d{2}$/', $ticket->opensTime->format('H:i:s'), $name);
        }

        // A typed value is kept, and an invalid one still fails.
        $browser->putJson("/admin/api/resources/tickets/{$id}", ['name' => 'Blank', 'stock' => 1, 'opensAt' => '2027-03-04T05:06', 'opensOn' => '2027-03-04', 'opensTime' => '07:08'], $headers)
            ->assertOk();
        $ticket = $this->ticket('Blank');
        self::assertSame('2027-03-04 05:06', $ticket->opensAt->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i'));
        self::assertSame('2027-03-04', $ticket->opensOn->format('Y-m-d'));
        self::assertSame('07:08', $ticket->opensTime->format('H:i'));
        $browser->putJson("/admin/api/resources/tickets/{$id}", ['name' => 'Blank', 'stock' => 1, 'opensAt' => 'CURRENT_TIMESTAMP'], $headers)
            ->assertUnprocessableEntity()
            ->assertJsonValidationErrors(['opensAt' => 'The Opens at field is invalid.']);
    }

    public function testFieldsWithoutADefaultStayRequiredAndDefaultsDoNotSkipValidation(): void
    {
        [$browser, $headers] = $this->browser();

        $browser->postJson('/admin/api/resources/tickets', ['name' => 'No stock', 'stock' => ''], $headers)
            ->assertUnprocessableEntity()
            ->assertJsonValidationErrors(['stock' => 'The Stock field is required.']);
        $browser->postJson('/admin/api/resources/tickets', ['name' => 'Bad', 'stock' => 1, 'price' => 'ten', 'priority' => 'urgent'], $headers)
            ->assertUnprocessableEntity()
            ->assertJsonValidationErrors(['price' => 'The Price field is invalid.', 'priority' => 'The Priority field is invalid.']);
        $this->assertDatabaseCount('tickets', 0);
    }

    protected function setUp(): void
    {
        if (!class_exists(\Arcano\ORM\ORM::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        parent::setUp();
        $this->actingAs(new TicketsAdmin());
    }

    protected function createApplication(): App
    {
        $app = new App(discoverPackages: false);
        $app->provider(new ArcanoServiceProvider(
            new DatabaseConfig('default', ['default' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]),
            new ArcanoSchemaCompiler(__DIR__ . '/Fixtures/Arcano'),
            migrations: __DIR__ . '/Fixtures/migrations',
        ));
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()->define('viewAdmin', static fn (Principal $user): bool => $user instanceof TicketsAdmin);
        Admin::panel($app, '/admin', loginUrl: '/login')->resource(new TicketAdmin());
        return $app;
    }

    private function ticket(string $name): Ticket
    {
        $this->arcano()->orm()->getHeap()->clean();
        $ticket = $this->arcano()->orm()->getRepository(Ticket::class)->findOne(['name' => $name]);
        self::assertInstanceOf(Ticket::class, $ticket, "The ticket {$name} is stored.");
        return $ticket;
    }

    /** @return array<string, int|string> The stored columns that may take a default. */
    private function stored(string $name): array
    {
        $row = $this->arcano()->database()->select(['price', 'quantity', 'capacity', 'priority', 'stock'])->from('tickets')
            ->where(['name' => $name])
            ->fetchAll()[0] ?? null;
        self::assertIsArray($row, "The ticket {$name} is stored.");
        $stored = [];
        foreach ($row as $column => $value) {
            $stored[(string) $column] = $column === 'priority' ? (string) $value : (int) $value;
        }
        return $stored;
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
}

final class TicketAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Ticket::class);
    }
}

final readonly class TicketsAdmin implements Principal
{
    public function identifier(): string
    {
        return 'root';
    }

    public function can(string $ability): bool
    {
        return false;
    }
}
