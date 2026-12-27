<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin;

use Nimbus\Admin\Admin;
use Nimbus\Admin\AdminController;
use Nimbus\Admin\AdminField;
use Nimbus\Admin\AdminResource;
use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Auth\SessionAuthenticator;
use Nimbus\Database\ArcanoSchemaCompiler;
use Nimbus\Database\ArcanoServiceProvider;
use Nimbus\Database\DatabaseConfig;
use Nimbus\Security\UrlSigner;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Storage\StorageConfig;
use Nimbus\Storage\StorageServiceProvider;
use Nimbus\Testing\RefreshDatabase;
use Nimbus\Testing\TestCase;
use Nimbus\Testing\TestClient;
use Nimbus\Testing\TestResponse;
use Nimbus\Tests\Admin\Fixtures\Arcano\Team;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A file field: multipart upload checked by content and size, stored under a generated name,
 * replaced and deleted with the record, linked by a signed URL on a private disk.
 */
#[CoversClass(AdminController::class)]
#[CoversClass(AdminField::class)]
final class AdminFileFieldTest extends TestCase
{
    use RefreshDatabase;

    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\x0f\x00\x00\x01\x01\x00\x05\x18\xd8N\x00\x00\x00\x00IEND\xaeB`\x82";

    private const string PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    private static string $root = '';

    private static bool $failSaving = false;

    protected function setUp(): void
    {
        self::$root = sys_get_temp_dir() . '/nimbus-admin-files-' . bin2hex(random_bytes(6));
        mkdir(self::$root . '/private', 0o777, true);
        mkdir(self::$root . '/public', 0o777, true);
        self::$failSaving = false;
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::$root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            \assert($entry instanceof \SplFileInfo);
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir(self::$root);
    }

    public function testAnImageIsStoredUnderAGeneratedNameAndLinkedBySignedUrl(): void
    {
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();

        $created = $this->multipart($browser, 'POST', '/admin/api/resources/teams', $headers, ['name' => 'Red'], ['logo' => ['../../../etc/evil.png', 'image/png', self::PNG]])
            ->assertCreated();

        $stored = $this->files('private');
        self::assertCount(1, $stored);
        self::assertMatchesRegularExpression('#^teams/logo/[0-9a-f]{40}\.png$#', $stored[0]);
        self::assertSame(self::PNG, file_get_contents(self::$root . '/private/' . $stored[0]));
        $this->assertDatabaseHas('teams', ['name' => 'Red', 'logo' => $stored[0]]);
        self::assertSame(basename($stored[0]), $created->json('data.display.logo'));
        $url = $created->json('data.values.logo');
        self::assertIsString($url);
        self::assertStringStartsWith('/files/download?', $url);
        $download = $this->open($url);
        $download->assertOk();
        // The route streams the file (its bytes are checked on the disk above).
        $download->assertHeader('content-type', 'image/png');
        self::assertStringContainsString('filename="' . basename($stored[0]) . '"', (string) $download->header('content-disposition'));
        $this->open(str_replace('signature=', 'signature=x', $url))->assertForbidden();
        $this->open(str_replace('logo%2F', 'logo%2F..%2F', $url))->assertForbidden();
    }

    public function testAnUploadTheFieldRefusesIsA422AndStoresNothing(): void
    {
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();

        foreach ([
            'html named .png' => [['avatar.png', 'image/png', '<html><body><script>alert(1)</script></body></html>'], 'The Logo file type is not accepted.'],
            'svg' => [['logo.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'], 'The Logo file type is not accepted.'],
            'too large' => [['big.png', 'image/png', self::PNG . str_repeat("\0", 2_000)], 'The Logo file must be at most 0 MB.'],
        ] as $case => [$file, $message]) {
            $this->multipart($browser, 'POST', '/admin/api/resources/teams', $headers, ['name' => $case], ['logo' => $file])
                ->assertUnprocessableEntity()
                ->assertJsonPath('errors.logo.0', $message);
            $this->assertDatabaseMissing('teams', ['name' => $case]);
        }
        self::assertSame([], $this->files('private'));
    }

    public function testReplacingRemovingAndDeletingCleanTheDisk(): void
    {
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();
        $id = $this->multipart($browser, 'POST', '/admin/api/resources/teams', $headers, ['name' => 'Red'], [
            'logo' => ['a.png', 'image/png', self::PNG],
            'brochure' => ['b.pdf', 'application/pdf', self::PDF],
        ])->assertCreated()->json('data.id');
        self::assertIsString($id);
        [$first] = $this->files('private');
        [$brochure] = $this->files('public');
        self::assertMatchesRegularExpression('#^teams/brochure/[0-9a-f]{40}\.pdf$#', $brochure);

        // A save without a file keeps it.
        $browser->putJson("/admin/api/resources/teams/{$id}", ['name' => 'Red 2', 'logo' => 'https://elsewhere.test/x.png'], $headers)->assertOk();
        self::assertSame([$first], $this->files('private'));
        $this->assertDatabaseHas('teams', ['name' => 'Red 2', 'logo' => $first]);

        $this->multipart($browser, 'POST', "/admin/api/resources/teams/{$id}", $headers, ['name' => 'Red 2'], ['logo' => ['c.png', 'image/png', self::PNG]])->assertOk();
        $second = $this->files('private');
        self::assertCount(1, $second);
        self::assertNotSame($first, $second[0], 'the replaced file is gone');
        $this->assertDatabaseHas('teams', ['id' => $id, 'logo' => $second[0]]);

        $this->multipart($browser, 'POST', "/admin/api/resources/teams/{$id}", $headers, ['name' => 'Red 2', 'logo__remove' => '1'], [])->assertOk();
        self::assertSame([], $this->files('private'));
        $this->assertDatabaseHas('teams', ['id' => $id, 'logo' => null]);

        $this->multipart($browser, 'POST', "/admin/api/resources/teams/{$id}", $headers, ['name' => 'Red 2'], ['logo' => ['d.png', 'image/png', self::PNG]])->assertOk();
        $browser->deleteJson("/admin/api/resources/teams/{$id}", null, $headers)->assertNoContent();
        self::assertSame([], $this->files('private'), 'deleting the record deletes its file');
        self::assertSame([$brochure], $this->files('public'), 'keepOnDelete() keeps the file');
    }

    public function testBulkDeleteDeletesTheFiles(): void
    {
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();
        $ids = [];
        foreach (['Red', 'Blue'] as $name) {
            $ids[] = $this->multipart($browser, 'POST', '/admin/api/resources/teams', $headers, ['name' => $name], ['logo' => ["{$name}.png", 'image/png', self::PNG]])->json('data.id');
        }
        self::assertCount(2, $this->files('private'));

        $browser->postJson('/admin/api/resources/teams/bulk', ['action' => 'delete', 'ids' => $ids], $headers)->assertOk();

        self::assertSame([], $this->files('private'));
    }

    public function testAFailedSaveDeletesTheNewFileAndKeepsTheOldOne(): void
    {
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();
        $id = $this->multipart($browser, 'POST', '/admin/api/resources/teams', $headers, ['name' => 'Red'], ['logo' => ['a.png', 'image/png', self::PNG]])->json('data.id');
        $before = $this->files('private');

        self::$failSaving = true;
        $this->multipart($browser, 'POST', "/admin/api/resources/teams/{$id}", $headers, ['name' => 'Red'], ['logo' => ['b.png', 'image/png', self::PNG]])
            ->assertStatus(500);

        self::assertSame($before, $this->files('private'));
    }

    public function testTheUploadNeedsTheCsrfTokenAndTheAdminAbility(): void
    {
        $this->actingAs(new AdminUser('root'));
        [$browser] = $this->browser();
        $this->multipart($browser, 'POST', '/admin/api/resources/teams', [], ['name' => 'No token'], ['logo' => ['a.png', 'image/png', self::PNG]])
            ->assertStatus(419);

        // The same session and CSRF token, for a user without viewAdmin: the token passes, the gate refuses.
        [$root, $headers] = $this->browser();
        $this->multipart($root->actingAs(new AdminUser('reader')), 'POST', '/admin/api/resources/teams', $headers, ['name' => 'Reader'], ['logo' => ['a.png', 'image/png', self::PNG]])
            ->assertForbidden();

        self::assertSame([], $this->files('private'));
        $this->assertDatabaseMissing('teams', ['name' => 'Reader']);
    }

    public function testTheMetaDescribesTheFieldAndAPublicDiskLinksPublicly(): void
    {
        $this->actingAs(new AdminUser('root'));
        [$browser, $headers] = $this->browser();
        $fields = $browser->getJson('/admin/api/meta')->assertOk()->json('resources.0.fields');
        self::assertIsArray($fields);
        $byName = array_column(array_filter($fields, is_array(...)), null, 'name');
        self::assertSame('file', $byName['logo']['type'] ?? null);
        self::assertSame(['image' => true, 'accept' => AdminField::IMAGE_TYPES, 'maxSize' => 1_000], $byName['logo']['file'] ?? null);
        self::assertSame(['image' => false, 'accept' => ['application/pdf'], 'maxSize' => 10 * 1024 * 1024], $byName['brochure']['file'] ?? null);
        self::assertFalse($byName['logo']['sortable'] ?? true);

        $row = $this->multipart($browser, 'POST', '/admin/api/resources/teams', $headers, ['name' => 'Red'], ['brochure' => ['b.pdf', 'application/pdf', self::PDF]])->assertCreated();
        self::assertSame('https://cdn.example.test/' . $this->files('public')[0], $row->json('data.values.brochure'));
        self::assertNull($row->json('data.values.logo'));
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
        $app->provider(new StorageServiceProvider(new StorageConfig('private', [
            'private' => ['driver' => 'local', 'root' => self::$root . '/private'],
            'public' => ['driver' => 'local', 'root' => self::$root . '/public', 'url' => 'https://cdn.example.test'],
        ]), routes: '/files', signer: new UrlSigner(str_repeat('k', 32))));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()->define('viewAdmin', static fn (Principal $user): bool => $user->identifier() !== 'reader');
        Admin::panel($app, '/admin', loginUrl: '/login')->resource(new class () extends AdminResource {
            protected string $entity = Team::class;

            public function fields(array $fields): array
            {
                unset($fields['members']);
                $fields['logo'] = AdminField::file('logo')->image()->maxSize(1_000)->nullable();
                $fields['brochure'] = AdminField::file('brochure', 'public')->accept('application/pdf')->keepOnDelete()->nullable();
                return $fields;
            }

            public function saving(object $entity, bool $creating): void
            {
                if (AdminFileFieldTest::failSaving()) {
                    throw new \RuntimeException('The database is gone.');
                }
            }
        });
        return $app;
    }

    public static function failSaving(): bool
    {
        return self::$failSaving;
    }

    /** @return list<string> Paths on a disk, sorted. */
    private function files(string $disk): array
    {
        $files = [];
        $root = self::$root . '/' . $disk;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            \assert($entry instanceof \SplFileInfo);
            $files[] = substr($entry->getPathname(), strlen($root) + 1);
        }
        sort($files);
        return $files;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $fields
     * @param array<string, array{string, string, string}> $files Field => [client name, client type, content].
     */
    private function multipart(TestClient $client, string $method, string $path, array $headers, array $fields, array $files): TestResponse
    {
        $boundary = 'nimbus' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        foreach ($files as $name => [$filename, $type, $content]) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"; filename=\"{$filename}\"\r\nContent-Type: {$type}\r\n\r\n{$content}\r\n";
        }
        $body .= "--{$boundary}--\r\n";
        return $client->request($method, $path, [], $headers + ['content-type' => "multipart/form-data; boundary={$boundary}", 'accept' => 'application/json'], $body);
    }

    private function open(string $url): TestResponse
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        return $this->client()->request('GET', (string) parse_url($url, PHP_URL_PATH), $query);
    }

    /** @return array{TestClient, array<string, string>} */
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
