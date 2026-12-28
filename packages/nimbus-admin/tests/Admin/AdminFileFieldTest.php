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
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\ArcanoSchemaCompiler;
use Nimbus\Database\ArcanoServiceProvider;
use Nimbus\Database\DatabaseConfig;
use Nimbus\Http\UploadedFile;
use Nimbus\Security\UrlSigner;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Storage\Disk;
use Nimbus\Storage\StorageConfig;
use Nimbus\Storage\StorageManager;
use Nimbus\Storage\StorageServiceProvider;
use Nimbus\Testing\RefreshDatabase;
use Nimbus\Testing\TestCase;
use Nimbus\Testing\TestClient;
use Nimbus\Testing\TestResponse;
use Nimbus\Tests\Admin\Fixtures\Arcano\Product;
use Nimbus\Tests\Support\TelemetryLog;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * `file` and `image` fields: the upload goes to a Nimbus\Storage disk under a name the server
 * picks, the type is read from the content, and the disk never keeps a file that no record
 * points to (a replaced or cleared file, or the file of a save that failed).
 */
#[CoversClass(AdminController::class)]
#[CoversClass(AdminField::class)]
final class AdminFileFieldTest extends TestCase
{
    use RefreshDatabase;

    /** The smallest valid PNG: 1x1, one transparent pixel. */
    private const string PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1f\x15\xc4\x89\0\0\0\rIDATx\x9cc\0\x01\0\0\x05\0\x01\x0d\x0a\x2d\xb4\0\0\0\0IEND\xaeB`\x82";

    private const string PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    private static bool $storage = true;

    private string $root = '';

    public function testTheMetaDescribesTheFileFields(): void
    {
        $fields = $this->client()->getJson('/admin/api/meta')->assertOk()->json('resources.0.fields');
        self::assertIsArray($fields);
        $byName = array_column($fields, null, 'name');

        self::assertSame('image', $byName['photo']['type']);
        self::assertSame(['accept' => ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], 'maxBytes' => 10 * 1024 * 1024], $byName['photo']['file']);
        self::assertSame([true, true, false, false], [$byName['photo']['list'], $byName['photo']['form'], $byName['photo']['sortable'], $byName['photo']['filterable']]);
        self::assertSame('file', $byName['manual']['type']);
        self::assertSame(['accept' => ['application/pdf'], 'maxBytes' => 2048], $byName['manual']['file']);
        self::assertNull($byName['name']['file']);
    }

    public function testCreatingStoresTheFilesUnderNamesTheServerPicks(): void
    {
        [$browser, $headers] = $this->browser();

        $created = $this->multipart($browser, 'POST', '/admin/api/resources/products', $headers, ['name' => 'Mug'], [
            'photo' => ['../../../etc/passwd.png', 'image/png', self::PNG],
            'manual' => ['../manual.pdf', 'application/pdf', self::PDF],
        ])->assertCreated();

        $product = $this->product('Mug');
        self::assertMatchesRegularExpression('#^products/[0-9a-f]{40}\.png$#', (string) $product->photo);
        self::assertMatchesRegularExpression('#^[0-9a-f]{40}\.pdf$#', $product->manual);
        $this->disk()->assertExists((string) $product->photo, self::PNG)->assertExists($product->manual, self::PDF);
        self::assertSame([$product->manual, (string) $product->photo], $this->stored());
        self::assertSame($product->photo, $created->json('data.values.photo'));
        self::assertSame(basename((string) $product->photo), $created->json('data.display.photo'));
        self::assertSame(basename((string) $product->photo), $created->json('data.files.photo.name'));

        // The link is a temporary URL of the disk: it serves the file, and not once tampered with.
        $url = $created->json('data.files.photo.url');
        self::assertIsString($url);
        [$path, $query] = self::split($url);
        $download = $this->application()->handle(new Request('GET', $path, $query, [], ''), new Response())->export();
        self::assertSame([200, self::PNG], [$download['status'], implode('', $download['chunks'])]);
        self::assertSame(['image/png'], $download['headers']['content-type']);
        $query['signature'] = str_repeat('0', 64);
        self::assertSame(403, $this->client()->request('GET', $path, $query)->status());
    }

    public function testReplacingAFileDeletesTheOldOneOnceTheRecordIsSaved(): void
    {
        [$browser, $headers] = $this->browser();
        $id = $this->create($browser, $headers, 'Mug');
        $old = (string) $this->product('Mug')->photo;

        $gif = "GIF89a\x01\0\x01\0\x80\0\0\0\0\0\xff\xff\xff!\xf9\x04\x01\0\0\0\0,\0\0\0\0\x01\0\x01\0\0\x02\x02D\x01\0;";
        $this->multipart($browser, 'PUT', "/admin/api/resources/products/{$id}", $headers, ['name' => 'Mug'], ['photo' => ['new.gif', 'image/gif', $gif]])->assertOk();

        $new = (string) $this->product('Mug')->photo;
        self::assertMatchesRegularExpression('#^products/[0-9a-f]{40}\.gif$#', $new);
        $this->disk()->assertMissing($old)->assertExists($new, $gif);
        self::assertSame([$new], $this->stored());
    }

    /**
     * The Vue app saves an edit with a file through `POST {id}/update`: PAM streams a POST upload
     * and leaves the limits to the panel, while a PUT body over the listener limit is a runtime 413.
     */
    public function testAnEditWithAFileGoesThroughPostAndSavesLikePut(): void
    {
        [$browser, $headers] = $this->browser();
        $id = $this->create($browser, $headers, 'Mug', manual: true);
        $photo = (string) $this->product('Mug')->photo;
        $manual = (string) $this->product('Mug')->manual;

        $gif = "GIF89a\x01\0\x01\0\x80\0\0\0\0\0\xff\xff\xff!\xf9\x04\x01\0\0\0\0,\0\0\0\0\x01\0\x01\0\0\x02\x02D\x01\0;";
        $this->multipart($browser, 'POST', "/admin/api/resources/products/{$id}/update", $headers, ['name' => 'Big mug', 'manual' => ''], ['photo' => ['new.gif', 'image/gif', $gif]])
            ->assertOk()
            ->assertJsonPath('data.values.name', 'Big mug');
        $saved = $this->product('Big mug');
        $new = (string) $saved->photo;
        self::assertMatchesRegularExpression('#^products/[0-9a-f]{40}\.gif$#', $new);
        // The empty manual part clears the field, as in a PUT.
        self::assertSame('', $saved->manual);
        $this->disk()->assertMissing($photo)->assertMissing($manual)->assertExists($new, $gif);

        $pdf = self::PDF . str_repeat('%', 2049 - strlen(self::PDF));
        $this->multipart($browser, 'POST', "/admin/api/resources/products/{$id}/update", $headers, ['name' => 'Over'], ['manual' => ['m.pdf', 'application/pdf', $pdf]])
            ->assertUnprocessableEntity()
            ->assertJsonValidationErrors(['manual' => 'The Manual file must be at most 2 KB.']);
        $headers['content-type'] = 'multipart/form-data; boundary=x';
        try {
            // A photo PAM's server cut short while streaming the POST body.
            $_POST = ['name' => 'Cut'];
            $_FILES = ['photo' => ['name' => 'big.png', 'type' => 'image/png', 'tmp_name' => '', 'error' => \UPLOAD_ERR_FORM_SIZE, 'size' => 0]];
            $browser->request('POST', "/admin/api/resources/products/{$id}/update", headers: $headers + ['accept' => 'application/json'])
                ->assertUnprocessableEntity()
                ->assertJsonValidationErrors(['photo' => 'The Photo file must be at most 10 MB.']);
        } finally {
            $_POST = [];
            $_FILES = [];
        }
        self::assertSame($new, $this->product('Big mug')->photo);
        self::assertSame([$new], $this->stored());

        unset($headers['content-type']);
        $browser->postJson('/admin/api/resources/products/999/update', ['name' => 'Nobody'], $headers)->assertNotFound();
    }

    public function testSavingWithoutAFileKeepsIt(): void
    {
        [$browser, $headers] = $this->browser();
        $id = $this->create($browser, $headers, 'Mug');
        $photo = (string) $this->product('Mug')->photo;
        $this->disk()->put('elsewhere/secret.txt', 'not yours');

        // The JSON form sends the stored path back; any other path is no way to point at a file.
        $browser->putJson("/admin/api/resources/products/{$id}", ['name' => 'Big mug', 'photo' => $photo], $headers)->assertOk();
        $browser->putJson("/admin/api/resources/products/{$id}", ['name' => 'Big mug', 'photo' => 'elsewhere/secret.txt'], $headers)->assertOk();
        $browser->patchJson("/admin/api/resources/products/{$id}", ['name' => 'Bigger mug'], $headers)->assertOk();
        $this->multipart($browser, 'PUT', "/admin/api/resources/products/{$id}", $headers, ['name' => 'Biggest mug'], [
            // An empty file input, as a browser sends it.
            'photo' => ['', 'application/octet-stream', ''],
        ])->assertOk();

        self::assertSame($photo, $this->product('Biggest mug')->photo);
        self::assertSame(['elsewhere/secret.txt', $photo], $this->stored());
    }

    public function testClearingAFileDeletesIt(): void
    {
        [$browser, $headers] = $this->browser();
        $id = $this->create($browser, $headers, 'Mug', manual: true);
        $product = $this->product('Mug');

        $browser->patchJson("/admin/api/resources/products/{$id}", ['photo' => null], $headers)->assertOk();
        $this->multipart($browser, 'PUT', "/admin/api/resources/products/{$id}", $headers, ['name' => 'Mug', 'manual' => ''], [])->assertOk();

        $cleared = $this->product('Mug');
        // A nullable column becomes null, one that is never null becomes empty.
        self::assertSame([null, ''], [$cleared->photo, $cleared->manual]);
        $this->disk()->assertMissing([(string) $product->photo, $product->manual]);
        self::assertSame([], $this->stored());
    }

    public function testTheTypeComesFromTheContentNotFromTheNameOrTheClient(): void
    {
        [$browser, $headers] = $this->browser();
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(document.cookie)"><rect width="1" height="1"/></svg>';
        $cases = [
            'PHP named .png' => ['photo', ['shell.png', 'image/png', "<?php system(\$_GET['c']);\n"]],
            'SVG' => ['photo', ['logo.svg', 'image/svg+xml', $svg]],
            'HTML named .pdf' => ['manual', ['manual.pdf', 'application/pdf', '<html><body><script>alert(1)</script></body></html>']],
            'PNG where a PDF goes' => ['manual', ['manual.pdf', 'application/pdf', self::PNG]],
        ];
        foreach ($cases as $case => [$field, $file]) {
            $types = $field === 'photo' ? 'image/png, image/jpeg, image/webp, image/gif' : 'application/pdf';
            $label = $field === 'photo' ? 'Photo' : 'Manual';
            $this->multipart($browser, 'POST', '/admin/api/resources/products', $headers, ['name' => $case], [$field => $file])
                ->assertUnprocessableEntity()
                ->assertJsonValidationErrors([$field => "The {$label} file must be one of: {$types}."]);
        }
        $this->assertDatabaseCount('products', 0);
        self::assertSame([], $this->stored());
    }

    public function testAFileOverTheLimitIsAValidationError(): void
    {
        [$browser, $headers] = $this->browser();
        $pdf = self::PDF . str_repeat('%', 2048 - strlen(self::PDF));

        $this->multipart($browser, 'POST', '/admin/api/resources/products', $headers, ['name' => 'At the limit'], ['manual' => ['m.pdf', 'application/pdf', $pdf]])
            ->assertCreated();
        $this->multipart($browser, 'POST', '/admin/api/resources/products', $headers, ['name' => 'Over'], ['manual' => ['m.pdf', 'application/pdf', $pdf . '%']])
            ->assertUnprocessableEntity()
            ->assertJsonValidationErrors(['manual' => 'The Manual file must be at most 2 KB.']);

        $this->assertDatabaseMissing('products', ['name' => 'Over']);
        self::assertCount(1, $this->stored());
    }

    public function testUploadsPamsServerCutShortAreValidationErrors(): void
    {
        [$browser, $headers] = $this->browser();
        $headers['content-type'] = 'multipart/form-data; boundary=x';
        $cases = [
            'over upload_max_filesize' => [\UPLOAD_ERR_INI_SIZE, 'The Photo file must be at most ' . (ini_parse_quantity((string) ini_get('upload_max_filesize')) >= 10 << 20 ? '10 MB' : self::bytesText(ini_parse_quantity((string) ini_get('upload_max_filesize')))) . '.'],
            'over MAX_FILE_SIZE' => [\UPLOAD_ERR_FORM_SIZE, 'The Photo file must be at most 10 MB.'],
            'partial' => [\UPLOAD_ERR_PARTIAL, 'The Photo file did not arrive whole; send it again.'],
        ];
        try {
            foreach ($cases as $case => [$error, $message]) {
                // PAM's server streamed the body: no raw body, the fields in $_POST, the files in $_FILES.
                $_POST = ['name' => $case];
                $_FILES = ['photo' => ['name' => 'big.png', 'type' => 'image/png', 'tmp_name' => '', 'error' => $error, 'size' => 0]];
                $browser->request('POST', '/admin/api/resources/products', headers: $headers + ['accept' => 'application/json'])
                    ->assertUnprocessableEntity()
                    ->assertJsonValidationErrors(['photo' => $message]);
            }
        } finally {
            $_POST = [];
            $_FILES = [];
        }
        $this->assertDatabaseCount('products', 0);
    }

    public function testASaveThatFailsLeavesNoFileBehind(): void
    {
        [$browser, $headers] = $this->browser();
        $id = $this->create($browser, $headers, 'Mug');
        $photo = (string) $this->product('Mug')->photo;

        // The database refuses the record (a second product named Mug), after the files were written.
        $log = TelemetryLog::during(function () use ($browser, $headers, $id): void {
            $this->multipart($browser, 'POST', '/admin/api/resources/products', $headers, ['name' => 'Mug'], ['photo' => ['b.png', 'image/png', self::PNG]])
                ->assertUnprocessableEntity()
                ->assertJsonValidationErrors(['_']);
            // The resource's saving() hook refuses an update: the record keeps its file, the new one goes.
            $this->multipart($browser, 'PUT', "/admin/api/resources/products/{$id}", $headers, ['name' => 'Refused'], ['photo' => ['c.png', 'image/png', self::PNG]])
                ->assertStatus(500);
        });

        self::assertSame(
            [['warning', \Arcano\Database\Exception\StatementException\ConstrainException::class], ['error', \RuntimeException::class]],
            array_map(static fn (array $record): array => [$record['level'], $record['context']['exception'] ?? null], $log),
        );

        $this->assertDatabaseCount('products', 1);
        self::assertSame($photo, $this->product('Mug')->photo);
        self::assertSame([$photo], $this->stored());
    }

    public function testARequiredFileCannotBeLeftOutOrCleared(): void
    {
        [$browser, $headers] = $this->browser();

        $browser->postJson('/admin/api/resources/products', ['name' => 'No photo'], $headers)
            ->assertUnprocessableEntity()->assertJsonValidationErrors(['photo' => 'The Photo field is required.']);
        $id = $this->create($browser, $headers, 'Mug');
        $browser->putJson("/admin/api/resources/products/{$id}", ['name' => 'Mug', 'photo' => null], $headers)
            ->assertUnprocessableEntity()->assertJsonValidationErrors(['photo' => 'The Photo field is required.']);
        $browser->putJson("/admin/api/resources/products/{$id}", ['name' => 'Mug 2'], $headers)->assertOk();

        self::assertNotNull($this->product('Mug 2')->photo);
        self::assertCount(1, $this->stored());
    }

    public function testSeveralFilesInOneFieldAreInvalid(): void
    {
        [$browser, $headers] = $this->browser();

        $this->multipart($browser, 'POST', '/admin/api/resources/products', $headers, ['name' => 'Two'], [
            'photo[]' => ['a.png', 'image/png', self::PNG],
            'photo[] ' => ['b.png', 'image/png', self::PNG],
        ])->assertUnprocessableEntity()->assertJsonValidationErrors(['photo' => 'The Photo field is invalid.']);
        self::assertSame([], $this->stored());
    }

    public function testAFileFieldWithoutStorageFailsForEveryUser(): void
    {
        self::$storage = false;
        $app = $this->createApplication();
        $panel = Admin::panel($app, '/admin');
        $panel->resource($resource = new ProductAdmin());
        $arcano = $app->container()->get(ArcanoManager::class);
        self::assertInstanceOf(ArcanoManager::class, $arcano);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The image field photo of ' . Product::class . ' needs Nimbus\Storage: register the StorageServiceProvider.');
        (new AdminController($panel, $app->container(), $arcano))->describe('products', $resource);
    }

    public function testTheCspLetsThePanelShowImagesFromTheOriginsItNames(): void
    {
        $csp = $this->client()->getJson('/admin/api/meta')->assertOk()->header('content-security-policy');
        self::assertIsString($csp);
        self::assertStringContainsString("img-src 'self' data: blob: https://media.example.com http://127.0.0.1:9000;", $csp);
        self::assertStringContainsString("script-src 'self';", $csp);

        $panel = Admin::panel(new App(discoverPackages: false), '/admin');
        foreach (['media.example.com', 'https://media.example.com/', "https://a.example.com; script-src *", 'javascript:alert(1)'] as $origin) {
            try {
                $panel->allowImagesFrom($origin);
                self::fail("{$origin} was accepted.");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testFieldOptionsAreChecked(): void
    {
        self::assertSame(['application/pdf', 'text/csv'], AdminField::file('doc')->accept(['Application/PDF', 'text/csv', 'application/pdf'])->accept);
        self::assertSame('a/b', AdminField::file('doc')->directory('/a/b/')->directory);
        foreach ([static fn () => AdminField::file('doc')->accept(['pdf']), static fn () => AdminField::file('doc')->maxBytes(0),
            static fn () => AdminField::file('doc')->directory('a/../b'), static fn () => AdminField::file('doc')->directory('a//b')] as $index => $invalid) {
            try {
                $invalid();
                self::fail("Case {$index} was accepted.");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    protected function setUp(): void
    {
        if (!class_exists(\Arcano\ORM\ORM::class) || !class_exists(UploadedFile::class) || !interface_exists(\League\Flysystem\FilesystemOperator::class)) {
            self::markTestSkipped('Needs pushinbr/arcano, league/flysystem and pushinbr/nimbus 0.8.22 or later.');
        }
        $this->root = sys_get_temp_dir() . '/nimbus-admin-files-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/disk', 0o700, true);
        parent::setUp();
        $this->actingAs(new FilesAdmin());
    }

    protected function tearDown(): void
    {
        self::$storage = true;
        try {
            parent::tearDown();
        } finally {
            if (is_dir($this->root)) {
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($files as $file) {
                    $file instanceof \SplFileInfo && $file->isDir() ? rmdir($file->getPathname()) : unlink((string) $file);
                }
                rmdir($this->root);
            }
        }
    }

    protected function createApplication(): App
    {
        $app = new App(discoverPackages: false);
        $app->provider(new ArcanoServiceProvider(
            new DatabaseConfig('default', ['default' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]),
            new ArcanoSchemaCompiler(__DIR__ . '/Fixtures/Arcano'),
            migrations: __DIR__ . '/Fixtures/migrations',
        ));
        if (self::$storage) {
            // A private disk: no public URL, the links are signed routes of the application.
            $app->provider(new StorageServiceProvider(
                new StorageConfig('local', ['local' => ['driver' => 'local', 'root' => $this->root . '/disk']]),
                routes: '/files',
                signer: new UrlSigner(str_repeat('k', 32)),
            ));
        }
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()->define('viewAdmin', static fn (Principal $user): bool => $user instanceof FilesAdmin);
        $admin = new ProductAdmin();
        if ($this->name() === 'testARequiredFileCannotBeLeftOutOrCleared') {
            $admin->photo->required();
        }
        if (self::$storage) {
            $panel = Admin::panel($app, '/admin', loginUrl: '/login')->resource($admin);
            if ($this->name() === 'testTheCspLetsThePanelShowImagesFromTheOriginsItNames') {
                $panel->allowImagesFrom('https://media.example.com', 'HTTP://127.0.0.1:9000', 'https://media.example.com');
            }
        }
        return $app;
    }

    /**
     * Sends a multipart/form-data body, as the admin app does when the form has a file.
     *
     * @param array<string, string> $headers
     * @param array<string, string> $fields
     * @param array<string, array{string, string, string}> $files Field => [client name, client type, content].
     */
    private function multipart(TestClient $browser, string $method, string $path, array $headers, array $fields, array $files): TestResponse
    {
        $boundary = 'nimbus-admin-' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        foreach ($files as $name => [$client, $type, $content]) {
            $name = rtrim($name);
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"; filename=\"{$client}\"\r\nContent-Type: {$type}\r\n\r\n{$content}\r\n";
        }
        $body .= "--{$boundary}--\r\n";
        return $browser->request($method, $path, headers: $headers + [
            'content-type' => "multipart/form-data; boundary={$boundary}",
            'accept' => 'application/json',
        ], body: $body);
    }

    /**
     * Creates a product with a photo (and a manual) and returns its id.
     *
     * @param array<string, string> $headers
     */
    private function create(TestClient $browser, array $headers, string $name, bool $manual = false): string
    {
        $id = $this->multipart($browser, 'POST', '/admin/api/resources/products', $headers, ['name' => $name], [
            'photo' => ['p.png', 'image/png', self::PNG],
            ...($manual ? ['manual' => ['m.pdf', 'application/pdf', self::PDF]] : []),
        ])->assertCreated()->json('data.id');
        self::assertIsString($id);
        return $id;
    }

    private function product(string $name): Product
    {
        $this->arcano()->orm()->getHeap()->clean();
        $product = $this->arcano()->orm()->getRepository(Product::class)->findOne(['name' => $name]);
        self::assertInstanceOf(Product::class, $product, "The product {$name} is stored.");
        return $product;
    }

    private function disk(): Disk
    {
        $storage = $this->application()->container()->get(StorageManager::class);
        self::assertInstanceOf(StorageManager::class, $storage);
        return $storage->disk();
    }

    /** @return list<string> Every file on the disk, sorted by path. */
    private function stored(): array
    {
        $paths = [];
        foreach ($this->disk()->filesystem()->listContents('', true) as $entry) {
            if ($entry->isFile()) {
                $paths[] = $entry->path();
            }
        }
        sort($paths);
        return $paths;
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

    /** The panel's way of writing a size: whole or one decimal, in the largest unit. */
    private static function bytesText(int $bytes): string
    {
        foreach (['GB' => 1 << 30, 'MB' => 1 << 20, 'KB' => 1 << 10] as $unit => $size) {
            if ($bytes >= $size) {
                return rtrim(rtrim(number_format($bytes / $size, 1, '.', ''), '0'), '.') . ' ' . $unit;
            }
        }
        return $bytes . ' B';
    }

    /** @return array{string, array<string, mixed>} */
    private static function split(string $url): array
    {
        $path = parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertIsString($path);
        /** @var array<string, mixed> $query */
        return [$path, $query];
    }
}

final class ProductAdmin extends AdminResource
{
    public AdminField $photo;

    protected string $entity = Product::class;

    public function __construct()
    {
        parent::__construct();
        $this->photo = AdminField::image('photo')->directory('products');
    }

    public function fields(array $fields): array
    {
        $fields['photo'] = $this->photo;
        $fields['manual'] = AdminField::file('manual')->accept(['application/pdf'])->maxBytes(2048);
        return $fields;
    }

    public function saving(object $entity, bool $creating): void
    {
        if ($entity instanceof Product && $entity->name === 'Refused') {
            throw new \RuntimeException('Refused by the resource.');
        }
    }
}

final class FilesAdmin implements Principal
{
    public function identifier(): string
    {
        return 'files-admin';
    }

    public function can(string $ability): bool
    {
        return false;
    }
}
