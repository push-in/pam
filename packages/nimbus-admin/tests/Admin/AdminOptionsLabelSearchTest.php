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
use Nimbus\Testing\TestCase;
use Nimbus\Tests\Admin\OptionsFx\Band;
use Nimbus\Tests\Admin\OptionsFx\Club;
use Nimbus\Tests\Admin\OptionsFx\Crew;
use Nimbus\Tests\Admin\OptionsFx\Hive;
use Nimbus\Tests\Admin\OptionsFx\Lodge;
use Nimbus\Tests\Admin\OptionsFx\Mask;
use Nimbus\Tests\Admin\OptionsFx\Player;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The options of a belongsTo search the target's list columns and its option label, and a
 * column off the list matches only where the label shows it: neither which options come back
 * nor how many tells anything about a value the user cannot see.
 */
#[CoversClass(AdminController::class)]
final class AdminOptionsLabelSearchTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function hiddenEmails(): array
    {
        return ['hidden emails match the search' => ['bait-%d@example.test'], 'hidden emails do not' => ['user-%d@example.test']];
    }

    #[DataProvider('hiddenEmails')]
    public function testRowsThatMatchOnlyOnAHiddenColumnTakeNoneOfTheOptionPlaces(string $email): void
    {
        $clubs = [];
        for ($i = 1; $i <= 500; $i++) {
            $clubs[] = ['Club ' . $i, sprintf($email, $i)];
        }
        $clubs[] = ['bait club', 'club@example.test'];
        $this->seedClubs($clubs);

        self::assertSame(['bait club'], $this->labels('club', 'bait'));
    }

    public function testAHiddenColumnIsSearchedOnlyWhenItIsTheLabel(): void
    {
        $this->seedClubs([['Named', 'secret-1@example.test'], ['', 'secret-2@example.test']]);

        // The first club's label is its name: its email tells nothing. The second shows its email.
        self::assertSame(['secret-2@example.test'], $this->labels('club', 'secret'));
        self::assertSame(['Named'], $this->labels('club', 'nam'));
    }

    public function testAResourceWithItsOwnTitleSearchesOnlyItsListColumns(): void
    {
        $this->seedClubs([], [['Named', 'secret-1@example.test']]);

        self::assertSame([], $this->labels('crew', 'secret'));
        self::assertSame(['Crew Named'], $this->labels('crew', 'nam'));
    }

    public function testAVirtualTitleStopsTheLabelSearchBeforeTheColumnsAfterIt(): void
    {
        $this->seedClubs([]);
        $database = $this->arcano()->database();
        $database->execute('INSERT INTO bands (first, email) VALUES (?, ?)', ['Ada', 'ada.vip-4821@example.test']);
        $database->execute('INSERT INTO bands (first, email) VALUES (?, ?)', ['Bob', 'bob@example.test']);

        // title() shows the virtual name, never the email off the list.
        self::assertSame([], $this->labels('band', 'vip-48'));
        self::assertSame([], $this->labels('band', 'example'));
        self::assertSame(['Ada'], $this->labels('band', 'Ada'));
    }

    public function testAMagicTitleStopsTheLabelSearchBeforeTheColumnsAfterIt(): void
    {
        $this->seedClubs([]);
        $this->arcano()->database()->execute('INSERT INTO lodges (email) VALUES (?)', ['secret-1@example.test']);

        self::assertSame(['Lodge 1'], $this->labels('lodge', ''));
        self::assertSame([], $this->labels('lodge', 'secret'));
    }

    public function testAPrivateTitleColumnIsNotSearchedAsTheLabel(): void
    {
        $this->seedClubs([]);
        $this->arcano()->database()->execute('INSERT INTO hives (name, title) VALUES (?, ?)', ['secret-77', 'Hive A']);

        // title() cannot read the private name: the option shows the title, never the name.
        self::assertSame(['Hive A'], $this->labels('hive', 'Hive'));
        self::assertSame([], $this->labels('hive', 'secret-77'));
    }

    public function testAHookedTitleColumnStopsTheLabelSearch(): void
    {
        $this->seedClubs([]);
        $this->arcano()->database()->execute('INSERT INTO masks (name) VALUES (?)', ['5511-9999-0042']);

        // The column holds the whole value; title() shows only what the hook returns.
        self::assertSame(['***42'], $this->labels('mask', ''));
        self::assertSame([], $this->labels('mask', '5511'));
    }

    protected function createApplication(): App
    {
        $app = new App(discoverPackages: false);
        $app->provider(new ArcanoServiceProvider(
            new DatabaseConfig('default', ['default' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]),
            new ArcanoSchemaCompiler(__DIR__ . '/OptionsFx'),
        ));
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()->define('viewAdmin', static fn (Principal $user): bool => $user instanceof OptionsLabelUser);
        Admin::panel($app, '/admin', loginUrl: '/login')
            ->resource(new HiddenEmailClubAdmin())
            ->resource(new OwnTitleCrewAdmin())
            ->resource(new VirtualNameBandAdmin())
            ->resource(new IssetLodgeAdmin())
            ->resource(new PrivateNameHiveAdmin())
            ->resource(new MaskedNameAdmin())
            ->resource(new PlayerAdmin());
        return $app;
    }

    /**
     * @param list<array{string, string}> $clubs name, email
     * @param list<array{string, string}> $crews name, email
     */
    private function seedClubs(array $clubs, array $crews = []): void
    {
        $database = $this->arcano()->database();
        $database->execute('CREATE TABLE clubs (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL)');
        $database->execute('CREATE TABLE crews (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL)');
        $database->execute('CREATE TABLE players (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, club_id INTEGER NOT NULL, crew_id INTEGER NOT NULL, band_id INTEGER NOT NULL, lodge_id INTEGER NOT NULL, hive_id INTEGER NOT NULL, mask_id INTEGER NOT NULL)');
        $database->execute('CREATE TABLE bands (id INTEGER PRIMARY KEY AUTOINCREMENT, first TEXT NOT NULL, email TEXT NOT NULL)');
        $database->execute('CREATE TABLE lodges (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL)');
        $database->execute('CREATE TABLE hives (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, title TEXT NOT NULL)');
        $database->execute('CREATE TABLE masks (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $database->begin();
        foreach (['clubs' => $clubs, 'crews' => $crews] as $table => $rows) {
            foreach ($rows as [$name, $email]) {
                $database->execute("INSERT INTO {$table} (name, email) VALUES (?, ?)", [$name, $email]);
            }
        }
        $database->commit();
        $this->actingAs(new OptionsLabelUser());
    }

    /** @return list<string> */
    private function labels(string $field, string $q): array
    {
        $data = $this->client()->getJson("/admin/api/resources/players/options/{$field}?q=" . rawurlencode($q))->assertOk()->json('data');
        return array_column((array) $data, 'label');
    }
}

/** Keeps the email off its list. */
final class HiddenEmailClubAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Club::class);
    }

    public function fields(array $fields): array
    {
        $fields['email']->onList(false);
        return $fields;
    }
}

final class PlayerAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Player::class);
    }
}

/** Keeps the email off its list and writes its own label, which the SQL search cannot follow. */
final class OwnTitleCrewAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Crew::class);
    }

    public function fields(array $fields): array
    {
        $fields['email']->onList(false);
        return $fields;
    }

    public function title(object $entity): string
    {
        return 'Crew ' . parent::title($entity);
    }
}

/** Keeps the email off its list; the entity's name is virtual. */
final class VirtualNameBandAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Band::class);
    }

    public function fields(array $fields): array
    {
        $fields['email']->onList(false);
        return $fields;
    }
}

/** Keeps the email off its list; the entity's name comes from __isset()/__get(). */
final class IssetLodgeAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Lodge::class);
    }

    public function fields(array $fields): array
    {
        $fields['email']->onList(false);
        return $fields;
    }
}

/** Keeps the private name off its list. */
final class PrivateNameHiveAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Hive::class);
    }

    public function fields(array $fields): array
    {
        $fields['name']->onList(false);
        return $fields;
    }
}

/** Keeps the hooked name off its list, so only the label search could reach the column. */
final class MaskedNameAdmin extends AdminResource
{
    public function __construct()
    {
        parent::__construct(Mask::class);
    }

    public function fields(array $fields): array
    {
        $fields['name']->onList(false);
        return $fields;
    }
}

/** Without policies, viewAdmin is all the options need. */
final readonly class OptionsLabelUser implements Principal
{
    public function identifier(): string
    {
        return 'viewer';
    }

    public function can(string $ability): bool
    {
        return false;
    }
}
