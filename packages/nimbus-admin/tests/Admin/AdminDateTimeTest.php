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
use Nimbus\Database\ArcanoSchemaCompiler;
use Nimbus\Database\ArcanoServiceProvider;
use Nimbus\Database\DatabaseConfig;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Testing\RefreshDatabase;
use Nimbus\Testing\TestCase;
use Nimbus\Testing\TestClient;
use Nimbus\Testing\TestResponse;
use Nimbus\Tests\Admin\Fixtures\Arcano\Event;
use Nimbus\Validation\Input;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Saving a form nobody touched stores the same dates. A datetime is an instant: the panel shows
 * it, and reads it back, in the zone of the application. A date is a calendar day: it stays in
 * the zone of the database connection, where Arcano reads and writes it.
 *
 * A data set picks the zone of the application (the PHP default zone, set in setUp()), the zone
 * of the connection and whether the resource validates with an Input class (both read by
 * createApplication()). The database is always a SQLite file: the zones under test are the
 * panel's, and the raw stored text shows any shift.
 */
#[CoversClass(AdminController::class)]
final class AdminDateTimeTest extends TestCase
{
    use RefreshDatabase;

    private static ?string $path = null;

    private string $processZone = 'UTC';

    public static function setUpBeforeClass(): void
    {
        self::$path = tempnam(sys_get_temp_dir(), 'nimbus-admin-dates') ?: null;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$path !== null) {
            @unlink(self::$path);
            self::$path = null;
        }
    }

    /** @return iterable<string, array{string, string, bool}> Application zone, connection zone, Input class. */
    public static function zones(): iterable
    {
        yield 'Sao Paulo app, UTC database' => ['America/Sao_Paulo', 'UTC', false];
        yield 'UTC app, UTC database' => ['UTC', 'UTC', false];
        yield 'Tokyo app, UTC database' => ['Asia/Tokyo', 'UTC', false];
        yield 'UTC app, Sao Paulo database' => ['UTC', 'America/Sao_Paulo', false];
        yield 'Tokyo app, Sao Paulo database' => ['Asia/Tokyo', 'America/Sao_Paulo', false];
        yield 'Sao Paulo app, UTC database, Input class' => ['America/Sao_Paulo', 'UTC', true];
        yield 'Tokyo app, UTC database, Input class' => ['Asia/Tokyo', 'UTC', true];
    }

    #[DataProvider('zones')]
    public function testSavingAnUntouchedFormKeepsTheStoredDates(string $application, string $connection, bool $input): void
    {
        // 10:00:37 in Sao Paulo: an instant with seconds, like a timestamp the application wrote.
        $instant = new \DateTimeImmutable('2026-12-01T13:00:37Z');
        $event = new Event();
        $event->name = 'Launch';
        $event->startsAt = $instant;
        $event->day = new \DateTimeImmutable('2026-12-01', new \DateTimeZone($connection));
        $event->opensAt = new \DateTimeImmutable('2026-12-01 09:30:15', new \DateTimeZone($connection));
        $event->closesAt = '18:00:00';
        $this->arcano()->entityManager()->persist($event)->run();
        $id = (int) $event->id;
        $stored = $this->stored($id);
        self::assertSame([
            'starts_at' => $instant->setTimezone(new \DateTimeZone($connection))->format('Y-m-d H:i:s'),
            'day' => '2026-12-01 00:00:00',
            'opens_at' => '2026-12-01 09:30:15',
            'closes_at' => '18:00:00',
        ], $stored);

        $local = $instant->setTimezone(new \DateTimeZone($application));
        $this->client()->get('/admin/events')->assertOk()
            ->assertSee('<td>' . $local->format('Y-m-d H:i') . '</td>', false)
            ->assertSee('<td>2026-12-01</td>', false)
            ->assertSee('<td>09:30</td>', false)
            ->assertSee('<td>18:00:00</td>', false);

        [$browser, $token] = $this->browser("/admin/events/{$id}/edit");
        for ($save = 1; $save <= 3; $save++) {
            $form = $browser->get("/admin/events/{$id}/edit")->assertOk();
            $values = [];
            foreach (['name', 'startsAt', 'day', 'opensAt', 'closesAt'] as $name) {
                $values[$name] = self::value($form, $name);
            }
            self::assertSame([
                'name' => 'Launch',
                'startsAt' => $local->format('Y-m-d\TH:i:s'),
                'day' => '2026-12-01',
                'opensAt' => '09:30:15',
                'closesAt' => '18:00:00',
            ], $values, "Form of save {$save}.");
            $browser->post("/admin/events/{$id}", ['_token' => $token, '_method' => 'PUT'] + $values)->assertRedirect('/admin/events');
            self::assertSame($stored, $this->stored($id), "Stored values after save {$save}.");
        }
    }

    #[DataProvider('zones')]
    public function testNewRecordsStoreTheDatesAsTyped(string $application, string $connection, bool $input): void
    {
        [$browser, $token] = $this->browser('/admin/events/create');
        $typed = static fn (string $local): string => (new \DateTimeImmutable($local, new \DateTimeZone($application)))
            ->setTimezone(new \DateTimeZone($connection))
            ->format('Y-m-d H:i:s');

        $browser->post('/admin/events', ['_token' => $token, 'name' => 'Typed', 'startsAt' => '2026-12-01T10:00', 'day' => '2026-12-01', 'opensAt' => '09:30', 'closesAt' => '18:00'])
            ->assertRedirect('/admin/events');
        $browser->post('/admin/events', ['_token' => $token, 'name' => 'Seconds', 'startsAt' => '2026-12-01T10:00:37', 'opensAt' => '09:30:15'])
            ->assertRedirect('/admin/events');
        $browser->post('/admin/events', ['_token' => $token, 'name' => 'Invalid', 'opensAt' => '25:00'])
            ->assertRedirect('/admin/events/create');

        self::assertSame([
            'starts_at' => $typed('2026-12-01 10:00:00'),
            'day' => '2026-12-01 00:00:00',
            'opens_at' => '1970-01-01 09:30:00',
            'closes_at' => '18:00',
        ], $this->stored(name: 'Typed'));
        self::assertSame([
            'starts_at' => $typed('2026-12-01 10:00:37'),
            'day' => '',
            'opens_at' => '1970-01-01 09:30:15',
            'closes_at' => '',
        ], $this->stored(name: 'Seconds'));
        $this->assertDatabaseMissing('events', ['name' => 'Invalid']);
        $browser->get('/admin/events/create')->assertOk()->assertSee('The Opens at field is invalid.');
    }

    public function testTheFormShowsSecondsOnlyWhenTheValueHasThem(): void
    {
        $utc = new \DateTimeZone('UTC');
        $minute = $this->event('2026-12-01T13:00:00Z', new \DateTimeImmutable('2026-12-01 09:30:00', $utc), '18:00');
        $seconds = $this->event('2026-12-01T13:00:37Z', new \DateTimeImmutable('2026-12-01 09:30:15', $utc), '18:00:45');

        $form = $this->client()->get("/admin/events/{$minute}/edit")->assertOk();
        self::assertSame(['2026-12-01T10:00', '09:30', '18:00'], [self::value($form, 'startsAt'), self::value($form, 'opensAt'), self::value($form, 'closesAt')]);
        self::assertDoesNotMatchRegularExpression('/<input type="(datetime-local|time)"[^>]* step=/', $form->body());

        // Without step="1" a browser refuses to submit a value with seconds (step mismatch).
        $form = $this->client()->get("/admin/events/{$seconds}/edit")->assertOk()->body();
        self::assertMatchesRegularExpression('/<input type="datetime-local" value="2026-12-01T10:00:37"\s+step="1"\s[^>]*name="startsAt"/', $form);
        self::assertMatchesRegularExpression('/<input type="time" value="09:30:15"\s+step="1"\s[^>]*name="opensAt"/', $form);
        self::assertMatchesRegularExpression('/<input type="time" value="18:00:45"\s+step="1"\s[^>]*name="closesAt"/', $form);
    }

    protected function setUp(): void
    {
        if (!class_exists(\Arcano\ORM\ORM::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        $this->processZone = date_default_timezone_get();
        date_default_timezone_set($this->testZones()[0]);
        parent::setUp();
        $this->actingAs(new DatesAdmin());
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            date_default_timezone_set($this->processZone);
        }
    }

    protected function createApplication(): App
    {
        [, $connection, $input] = $this->testZones();
        $app = new App(discoverPackages: false);
        $app->provider(new ArcanoServiceProvider(
            new DatabaseConfig('default', ['default' => [
                'driver' => 'sqlite',
                'database' => self::$path ?? ':memory:',
                'prefix' => '',
                'timezone' => $connection,
            ]]),
            new ArcanoSchemaCompiler(__DIR__ . '/Fixtures/Arcano'),
            migrations: __DIR__ . '/Fixtures/migrations',
        ));
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()->define('viewAdmin', static fn (Principal $user): bool => $user instanceof DatesAdmin);
        Admin::panel($app, '/admin', loginUrl: '/login')->resource(new EventAdmin($input));
        return $app;
    }

    /** @return array{string, string, bool} The data set of the test, or a Sao Paulo app over a UTC database. */
    private function testZones(): array
    {
        $data = $this->providedData();
        return [
            is_string($data[0] ?? null) ? $data[0] : 'America/Sao_Paulo',
            is_string($data[1] ?? null) ? $data[1] : 'UTC',
            ($data[2] ?? false) === true,
        ];
    }

    /** Stores an event and returns its id. */
    private function event(string $startsAt, \DateTimeImmutable $opensAt, string $closesAt): int
    {
        $event = new Event();
        $event->name = $startsAt;
        $event->startsAt = new \DateTimeImmutable($startsAt);
        $event->opensAt = $opensAt;
        $event->closesAt = $closesAt;
        $this->arcano()->entityManager()->persist($event)->run();
        return (int) $event->id;
    }

    /** @return array<string, string> The raw date and time columns of an event, '' for null. */
    private function stored(?int $id = null, ?string $name = null): array
    {
        $row = $this->arcano()->database()->select(['starts_at', 'day', 'opens_at', 'closes_at'])->from('events')
            ->where($id !== null ? ['id' => $id] : ['name' => $name])
            ->fetchAll()[0] ?? null;
        self::assertIsArray($row, 'The event is stored.');
        $stored = [];
        foreach ($row as $column => $value) {
            $stored[(string) $column] = is_scalar($value) ? (string) $value : '';
        }
        return $stored;
    }

    /** @return array{TestClient, string} A client with the session of the page and its CSRF token. */
    private function browser(string $page): array
    {
        $response = $this->client()->get($page)->assertOk();
        preg_match('/name="_token" value="([a-f0-9]{40})"/', $response->body(), $match);
        self::assertArrayHasKey(1, $match, 'The page has a CSRF field.');
        return [$this->client()->withCookiesFrom($response), $match[1]];
    }

    /** The value a browser submits for the input named $name. */
    private static function value(TestResponse $form, string $name): string
    {
        $found = preg_match('/<input [^>]*value="([^"]*)"[^>]* name="' . preg_quote($name, '/') . '"/', $form->body(), $match);
        self::assertSame(1, $found, "The form has the {$name} input.");
        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
    }
}

final class EventAdmin extends AdminResource
{
    public function __construct(private readonly bool $validated = false)
    {
        parent::__construct(Event::class);
    }

    public function input(): ?string
    {
        return $this->validated ? EventInput::class : null;
    }
}

final class EventInput extends Input
{
    public string $name;

    public ?\DateTimeImmutable $startsAt = null;

    public ?\DateTimeImmutable $day = null;

    public ?string $opensAt = null;

    public ?string $closesAt = null;
}

final readonly class DatesAdmin implements Principal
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
