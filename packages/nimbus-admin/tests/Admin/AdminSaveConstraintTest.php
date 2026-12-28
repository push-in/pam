<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin;

use Arcano\Database\Exception\StatementException\ConstrainException;
use Nimbus\Admin\Admin;
use Nimbus\Admin\AdminController;
use Nimbus\Admin\AdminResource;
use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Auth\SessionAuthenticator;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoSchemaCompiler;
use Nimbus\Database\ArcanoServiceProvider;
use Nimbus\Database\DatabaseConfig;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Testing\RefreshDatabase;
use Nimbus\Testing\TestCase;
use Nimbus\Testing\TestClient;
use Nimbus\Testing\TestResponse;
use Nimbus\Tests\Admin\Fixtures\Arcano\Shipment;
use Nimbus\Tests\Support\TelemetryLog;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A save the database refuses (unique index, foreign key, NOT NULL) is a 422 about the record,
 * with a message that names no table, constraint or value; the details go to the log.
 */
#[CoversClass(AdminController::class)]
final class AdminSaveConstraintTest extends TestCase
{
    use RefreshDatabase;

    private const string CONFLICT = 'The record could not be saved: it conflicts with another record, points to a record that does not exist, or leaves out a required value.';

    public function testADuplicateIsAnErrorOnTheRecordWhenCreatingAndUpdating(): void
    {
        [$browser, $headers] = $this->browser();
        $browser->postJson('/admin/api/resources/shipments', ['code' => 'J1', 'note' => 'boxed'], $headers)->assertCreated();
        $id = $browser->postJson('/admin/api/resources/shipments', ['code' => 'J2', 'note' => 'boxed'], $headers)->assertCreated()->json('data.id');
        self::assertIsString($id);

        $responses = [];
        $log = TelemetryLog::during(function () use ($browser, $headers, $id, &$responses): void {
            $responses[] = $browser->postJson('/admin/api/resources/shipments', ['code' => 'J1', 'note' => 'boxed'], $headers);
            $responses[] = $browser->putJson("/admin/api/resources/shipments/{$id}", ['code' => 'J1', 'note' => 'moved'], $headers);
            $responses[] = $browser->patchJson("/admin/api/resources/shipments/{$id}", ['code' => 'J1'], $headers);
        });

        foreach ($responses as $response) {
            $this->assertRefused($response, 'J1');
        }
        $this->assertWarnings($log, 3);
        $this->assertDatabaseCount('shipments', 2);
        $this->arcano()->orm()->getHeap()->clean();
        $stored = $this->arcano()->orm()->getRepository(Shipment::class)->findByPK((int) $id);
        self::assertInstanceOf(Shipment::class, $stored);
        self::assertSame(['J2', 'boxed'], [$stored->code, $stored->note]);
    }

    public function testAMissingParentAndANullInANotNullColumnAreErrorsOnTheRecord(): void
    {
        // SQLite checks foreign keys only when the connection asks for it, and the pragma is a
        // no-op inside the transaction RefreshDatabase keeps open: set it between two.
        $databases = $this->application()->container()->get(ArcanoDatabaseProvider::class);
        self::assertInstanceOf(ArcanoDatabaseProvider::class, $databases);
        $databases->rollbackPinned();
        $this->arcano()->database()->execute('PRAGMA foreign_keys = ON');
        $databases->beginPinned();
        self::assertSame([['foreign_keys' => 1]], $this->arcano()->database()->query('PRAGMA foreign_keys')->fetchAll());
        $this->arcano()->database()->insert('teams')->values(['name' => 'Blue'])->run();
        [$browser, $headers] = $this->browser();

        $responses = [];
        $log = TelemetryLog::during(function () use ($browser, $headers, &$responses): void {
            $responses[] = $browser->postJson('/admin/api/resources/shipments', ['code' => 'F1', 'teamId' => 999, 'note' => 'boxed'], $headers);
            $responses[] = $browser->postJson('/admin/api/resources/shipments', ['code' => 'N1', 'note' => null], $headers);
        });

        $this->assertRefused($responses[0], 'F1');
        $this->assertRefused($responses[1], 'N1');
        $this->assertWarnings($log, 2);
        $this->assertDatabaseCount('shipments', 0);
        $browser->postJson('/admin/api/resources/shipments', ['code' => 'F2', 'teamId' => 1, 'note' => 'ok'], $headers)->assertCreated();
    }

    protected function setUp(): void
    {
        if (!class_exists(\Arcano\ORM\ORM::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        parent::setUp();
        $this->actingAs(new ShipmentsAdmin());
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
        $app->gate()->define('viewAdmin', static fn (Principal $user): bool => $user instanceof ShipmentsAdmin);
        Admin::panel($app, '/admin', loginUrl: '/login')->resource(new ShipmentAdmin());
        return $app;
    }

    private function assertRefused(TestResponse $response, string $value): void
    {
        $response->assertUnprocessableEntity()->assertJsonPath('errors', ['_' => [self::CONFLICT]]);
        // Nothing of the statement reaches the client.
        foreach (['SQLSTATE', 'UNIQUE', 'FOREIGN', 'NOT NULL', 'constraint', 'shipments', 'team_id', $value] as $leak) {
            self::assertStringNotContainsStringIgnoringCase($leak, $response->body());
        }
    }

    /** @param list<array{level: string, message: string, context: array<array-key, mixed>}> $log */
    private function assertWarnings(array $log, int $count): void
    {
        self::assertSame(
            array_fill(0, $count, ['warning', 'Admin save refused by a database constraint', 'shipments', ConstrainException::class]),
            array_map(static fn (array $record): array => [$record['level'], $record['message'], $record['context']['resource'] ?? null, $record['context']['exception'] ?? null], $log),
        );
        foreach ($log as $record) {
            // The log keeps the driver's words for whoever debugs it.
            self::assertIsString($record['context']['message'] ?? null);
            self::assertStringContainsString('SQLSTATE', $record['context']['message']);
        }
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

final class ShipmentAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Shipment::class);
    }
}

final readonly class ShipmentsAdmin implements Principal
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
