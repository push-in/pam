<?php

declare(strict_types=1);

namespace Nimbus\Tests\Testing;

use Nimbus\App;
use Nimbus\Container\Container;
use Nimbus\Security\UrlSigner;
use Nimbus\Storage\Disk;
use Nimbus\Storage\StorageConfig;
use Nimbus\Storage\StorageManager;
use Nimbus\Storage\StorageServiceProvider;
use Nimbus\Testing\Storage;
use Nimbus\Testing\TestCase;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A disk faked in an application that serves its storage routes signs download and upload
 * URLs as the real disk does, and those URLs reach the fake (board #1478).
 */
#[CoversClass(Storage::class)]
#[CoversClass(StorageManager::class)]
final class StorageFakeSignedUrlsTest extends TestCase
{
    private string $root;

    protected function createApplication(): App
    {
        $this->root = sys_get_temp_dir() . '/nimbus-real-disk-' . bin2hex(random_bytes(6));
        $app = new App(discoverPackages: false);
        $app->provider(new StorageServiceProvider(
            new StorageConfig('local', ['local' => ['driver' => 'local', 'root' => $this->root]], 'https://api.example.test'),
            routes: '/files',
            signer: new UrlSigner(str_repeat('k', 32)),
        ));
        // what an application does: store the upload, answer with a link to download it
        $app->post('/avatars', static function (Request $request, Container $container, Response $response): Response {
            $disk = $container->get(Disk::class);
            if (!$disk instanceof Disk) {
                throw new \LogicException('The default disk is not bound.');
            }
            $disk->put('avatars/1.txt', $request->body());
            return $response->json([
                'download' => $disk->temporaryUrl('avatars/1.txt', 300),
                'upload' => $disk->temporaryUploadUrl('avatars/2.txt', 300, 64, 'text/plain'),
            ], 201);
        });
        return $app;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        self::assertDirectoryDoesNotExist($this->root, 'The fake must not write to the real disk.');
    }

    public function testFakedDiskSignsUrlsThatReachTheFake(): void
    {
        $disk = Storage::fake();

        $created = $this->client()->request('POST', '/avatars', [], ['content-type' => 'text/plain'], 'first')->assertStatus(201);
        $download = $created->json('download');
        $upload = $created->json('upload');
        self::assertIsString($download);
        self::assertIsString($upload);
        self::assertStringStartsWith('https://api.example.test/files/download?', $download);
        self::assertStringStartsWith('https://api.example.test/files/upload?', $upload);

        [$path, $query] = self::split($download);
        $file = $this->client()->request('GET', $path, $query)->assertStatus(200);
        self::assertSame('first', $file->body());

        [$path, $query] = self::split($upload);
        $this->client()->request('PUT', $path, $query, ['content-type' => 'text/plain', 'content-length' => '6'], 'second')
            ->assertStatus(201);
        $disk->assertExists('avatars/1.txt', 'first')->assertExists('avatars/2.txt', 'second');
    }

    public function testNamedFakedDiskSignsUrlsForItsOwnName(): void
    {
        $avatars = Storage::fake('avatars');
        $avatars->put('a.txt', 'named');

        [$path, $query] = self::split($avatars->temporaryUrl('a.txt', 60));
        self::assertSame('named', $this->client()->request('GET', $path, $query)->assertStatus(200)->body());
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
