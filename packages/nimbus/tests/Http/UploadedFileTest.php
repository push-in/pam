<?php

declare(strict_types=1);

namespace Nimbus\Tests\Http;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Nimbus\Http\FormData;
use Nimbus\Http\RequestData;
use Nimbus\Http\UploadedFile;
use Nimbus\Storage\Disk;
use Pam\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * PAM's server streams the files of a multipart/form-data body to temporary files and fills
 * $_FILES for the request; the test client keeps the raw body.
 */
#[CoversClass(UploadedFile::class)]
#[CoversClass(FormData::class)]
#[CoversClass(RequestData::class)]
final class UploadedFileTest extends TestCase
{
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\x0f\x00\x00\x01\x01\x00\x05\x18\xd8N\x00\x00\x00\x00IEND\xaeB`\x82";

    /** @var array<array-key, mixed> */
    private array $files = [];

    private string $directory = '';

    protected function setUp(): void
    {
        $this->files = $_FILES;
        $this->directory = sys_get_temp_dir() . '/nimbus-upload-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/tmp', 0o777, true);
        mkdir($this->directory . '/disk', 0o777, true);
    }

    protected function tearDown(): void
    {
        $_FILES = $this->files;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            \assert($entry instanceof \SplFileInfo);
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    public function testAFileStreamedByThePamServerIsReadFromItsTemporaryFile(): void
    {
        $_FILES = ['avatar' => $this->upload('../../etc/avatar.png', 'image/png', self::PNG)];
        $request = self::streamed();

        $file = FormData::file($request, 'avatar');

        self::assertInstanceOf(UploadedFile::class, $file);
        self::assertTrue($file->isValid());
        self::assertSame('../../etc/avatar.png', $file->clientName);
        self::assertSame('image/png', $file->clientMediaType);
        self::assertSame(strlen(self::PNG), $file->size);
        self::assertSame('image/png', $file->mediaType());
        self::assertSame(self::PNG, $file->contents());
        $stream = $file->stream();
        self::assertSame(self::PNG, stream_get_contents($stream));
        fclose($stream);

        $path = $file->store($this->disk(), '/avatars/');

        self::assertMatchesRegularExpression('#^avatars/[0-9a-f]{40}\.png$#', $path);
        self::assertSame(self::PNG, $this->disk()->get($path));
        self::assertFileDoesNotExist($this->directory . '/etc/avatar.png', 'the client name never reaches the path');
        self::assertNotSame($path, $file->store($this->disk(), 'avatars'), 'every store() gets a new name');
    }

    public function testTheTypeComesFromTheContentNotFromTheClient(): void
    {
        $_FILES = ['avatar' => $this->upload('avatar.png', 'image/png', '<html><body><script>alert(1)</script></body></html>')];

        $file = FormData::file(self::streamed(), 'avatar');

        self::assertNotNull($file);
        self::assertSame('image/png', $file->clientMediaType);
        self::assertSame('text/html', $file->mediaType());
        self::assertStringEndsWith('.bin', $file->store($this->disk()), 'an unknown type never gets the client extension');
    }

    public function testBracketedFieldsGiveListsAndMapsInBothLayouts(): void
    {
        $first = $this->upload('a.png', 'image/png', self::PNG);
        $second = $this->upload('b.txt', 'text/plain', "line\n");
        $front = $this->upload('front.txt', 'text/plain', 'front');
        $_FILES = [
            'photos' => self::phpLayout([0 => $first, 1 => $second]),
            'doc' => self::phpLayout(['front' => $front]),
        ];

        foreach ([self::streamed(), self::raw()] as $request) {
            $files = FormData::files($request);
            $photos = $files['photos'] ?? null;
            self::assertIsArray($photos);
            self::assertCount(2, $photos);
            self::assertInstanceOf(UploadedFile::class, $photos[0]);
            self::assertInstanceOf(UploadedFile::class, $photos[1]);
            self::assertSame(['a.png', self::PNG], [$photos[0]->clientName, $photos[0]->contents()]);
            self::assertSame(['b.txt', "line\n"], [$photos[1]->clientName, $photos[1]->contents()]);
            $doc = $files['doc'] ?? null;
            self::assertIsArray($doc);
            self::assertInstanceOf(UploadedFile::class, $doc['front']);
            self::assertSame('front', $doc['front']->contents());
            self::assertNull(FormData::file($request, 'photos'), 'a field with several files is not a single file');
            self::assertSame("line\n", RequestData::file($request, 'photos.1')?->contents());
            self::assertTrue(RequestData::hasFile($request, 'doc.front'));
            self::assertFalse(RequestData::hasFile($request, 'doc.back'));
        }
    }

    public function testARawBodyGivesItsFilePartsAndKeepsTheFieldsApart(): void
    {
        $_FILES = ['avatar' => $this->upload('from-another-request.png', 'image/png', self::PNG)];
        $binary = implode('', array_map('chr', range(0, 255))) . "\r\n--XQ\r\n";
        $body = "--XQA\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nHello\r\n"
            . "--XQA\r\nContent-Disposition: form-data; name=\"avatar\"; filename=\"me.bin\"\r\nContent-Type: application/x-thing\r\n\r\n{$binary}\r\n"
            . "--XQA\r\nContent-Disposition: form-data; name=\"note\"; filename=\"note.txt\"\r\n\r\nplain\r\n--XQA--\r\n";
        $request = new Request('POST', '/', [], ['content-type' => ['multipart/form-data; boundary=XQA']], $body);

        self::assertSame(['title' => 'Hello'], FormData::parse($request));
        $avatar = FormData::file($request, 'avatar');
        self::assertNotNull($avatar);
        self::assertSame(['me.bin', 'application/x-thing', strlen($binary)], [$avatar->clientName, $avatar->clientMediaType, $avatar->size]);
        self::assertSame($binary, $avatar->contents(), 'the raw body wins over $_FILES');
        self::assertSame('application/octet-stream', FormData::file($request, 'note')?->clientMediaType);
        self::assertSame('plain', RequestData::file($request, 'note')?->contents());
    }

    public function testAnEmptyFileInputInARawBodyIsNoFileAsOnPamsServer(): void
    {
        $body = "--XQA\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"\"\r\nContent-Type: application/octet-stream\r\n\r\n\r\n"
            . "--XQA\r\nContent-Disposition: form-data; name=\"photos[]\"; filename=\"\"\r\n\r\nignored\r\n--XQA--\r\n";
        $request = new Request('POST', '/', [], ['content-type' => ['multipart/form-data; boundary=XQA']], $body);

        $doc = FormData::file($request, 'doc');
        self::assertNotNull($doc, 'the field is there, like $_FILES[doc] with error 4');
        self::assertSame(['', \UPLOAD_ERR_NO_FILE, 0, false], [$doc->clientName, $doc->error, $doc->size, $doc->isValid()]);
        self::assertFalse(RequestData::hasFile($request, 'doc'));
        self::assertFalse(RequestData::hasFile($request, 'photos.0'));
        self::assertSame([], FormData::parse($request), 'an empty file input is not a text field');
    }

    public function testTheDispositionParametersAreReadInAnyOrderAndUnescaped(): void
    {
        $body = "--XQA\r\ncontent-disposition: form-data; filename=\"a.txt\"; name=\"doc\"\r\n\r\nA\r\n"
            . "--XQA\r\nContent-Disposition: form-data; name=\"quoted\"; filename=\"a\\\"b;name=x.txt\"\r\n\r\nB\r\n"
            . "--XQA\r\nContent-Disposition: form-data; name=bare\r\n\r\nC\r\n--XQA--\r\n";
        $request = new Request('POST', '/', [], ['content-type' => ['multipart/form-data; boundary=XQA']], $body);

        self::assertSame(['a.txt', 'A'], [FormData::file($request, 'doc')?->clientName, FormData::file($request, 'doc')?->contents()]);
        self::assertSame('a"b;name=x.txt', FormData::file($request, 'quoted')?->clientName);
        self::assertNull(FormData::file($request, 'x.txt'));
        self::assertSame(['bare' => 'C'], FormData::parse($request));
    }

    public function testARawBodyKeepsPhpsNestingLimitAndADeepFieldCannotCrashTheWorker(): void
    {
        $level = (int) ini_get('max_input_nesting_level');
        $body = "--XQA\r\nContent-Disposition: form-data; name=\"ok" . str_repeat('[]', $level) . "\"; filename=\"a.txt\"\r\n\r\nA\r\n"
            . "--XQA\r\nContent-Disposition: form-data; name=\"deep" . str_repeat('[]', $level + 1) . "\"; filename=\"b.txt\"\r\n\r\nB\r\n--XQA--\r\n";
        $files = FormData::files(new Request('PUT', '/', [], ['content-type' => ['multipart/form-data; boundary=XQA']], $body));
        self::assertSame(['ok'], array_keys($files), 'PHP drops a field nested deeper than max_input_nesting_level');

        // A tree 100,000 levels deep overflows the stack when it is freed (SIGSEGV, a worker that
        // dies with every request on it), so the check runs in its own process.
        $script = <<<'PHP'
            require $argv[1];
            $body = "--XQA\r\nContent-Disposition: form-data; name=a" . str_repeat('[]', 100000) . "; filename=\"x.txt\"\r\n\r\nhi\r\n--XQA--\r\n";
            $request = new Pam\Http\Request('PUT', '/', [], ['content-type' => ['multipart/form-data; boundary=XQA']], $body);
            $fiber = new Fiber(static fn (): int => count(Nimbus\Http\FormData::files($request)));
            $fiber->start();
            echo 'files=', $fiber->getReturn();
            PHP;
        $process = proc_open([\PHP_BINARY, '-d', 'memory_limit=128M', '-r', $script, \dirname(__DIR__, 2) . '/vendor/autoload.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $status = proc_close($process);
        self::assertSame([0, 'files=0'], [$status, $output], (string) $errors);
    }

    public function testARawBodyKeepsPhpsFileCountLimit(): void
    {
        $limit = (int) ini_get('max_file_uploads');
        $body = "--XQA\r\nContent-Disposition: form-data; name=\"empty\"; filename=\"\"\r\n\r\n\r\n";
        for ($i = 0; $i <= $limit; $i++) {
            $body .= "--XQA\r\nContent-Disposition: form-data; name=\"photos[]\"; filename=\"{$i}.txt\"\r\n\r\n{$i}\r\n";
        }
        $files = FormData::files(new Request('PUT', '/', [], ['content-type' => ['multipart/form-data; boundary=XQA']], $body . "--XQA--\r\n"));

        self::assertIsArray($files['photos']);
        self::assertCount($limit, $files['photos'], 'PHP skips the files after max_file_uploads');
        $last = end($files['photos']);
        self::assertInstanceOf(UploadedFile::class, $last);
        self::assertSame((string) ($limit - 1), $last->contents());
        self::assertInstanceOf(UploadedFile::class, $files['empty'], 'an empty file input does not count');
    }

    public function testALongQuotedNameIsReadWithoutExhaustingThePcreStack(): void
    {
        $name = str_repeat('x', 300_000);
        $body = "--XQA\r\nContent-Disposition: form-data; name=\"{$name}\"; filename=\"a\\\"b.txt\"\r\n\r\nA\r\n--XQA--\r\n";

        self::assertSame('a"b.txt', FormData::file(new Request('PUT', '/', [], ['content-type' => ['multipart/form-data; boundary=XQA']], $body), $name)?->clientName);
    }

    public function testAFailedUploadIsReportedAndCannotBeRead(): void
    {
        $_FILES = [
            'big' => ['name' => 'big.mov', 'full_path' => 'big.mov', 'type' => 'video/quicktime', 'tmp_name' => '', 'error' => \UPLOAD_ERR_INI_SIZE, 'size' => 0],
            'lost' => ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => '', 'error' => \UPLOAD_ERR_OK, 'size' => 3],
        ];
        $request = self::streamed();

        $big = FormData::file($request, 'big');
        self::assertNotNull($big);
        self::assertFalse($big->isValid());
        self::assertSame(\UPLOAD_ERR_INI_SIZE, $big->error);
        self::assertFalse(RequestData::hasFile($request, 'big'));
        self::assertSame(\UPLOAD_ERR_NO_FILE, FormData::file($request, 'lost')?->error, 'no temporary file is no file');
        foreach ([static fn () => $big->contents(), static fn () => $big->mediaType(), static fn () => $big->stream(), fn () => $big->store($this->disk())] as $read) {
            try {
                $read();
                self::fail('A failed upload was read.');
            } catch (\LogicException $failed) {
                self::assertSame('The upload big.mov failed (error 1).', $failed->getMessage());
            }
        }
    }

    public function testOnlyMultipartRequestsHaveFiles(): void
    {
        $_FILES = ['avatar' => $this->upload('a.png', 'image/png', self::PNG)];

        foreach (['application/json', 'application/x-www-form-urlencoded', 'text/plain', ''] as $type) {
            $request = new Request('POST', '/', [], $type === '' ? [] : ['content-type' => [$type]], '');
            self::assertSame([], FormData::files($request), $type);
            self::assertNull(RequestData::file($request, 'avatar'));
        }
        $part = static fn (int $bytes): string => "--XQA\r\nContent-Disposition: form-data; name=\"big\"; filename=\"big.bin\"\r\n\r\n"
            . str_repeat('x', $bytes) . "\r\n--XQA--\r\n";
        $type = ['content-type' => ['multipart/form-data; boundary=XQA']];
        $limit = 8 * 1024 * 1024;
        $fits = $part($limit - strlen($part(0)));
        self::assertSame($limit, strlen($fits));
        self::assertSame($limit - strlen($part(0)), FormData::file(new Request('POST', '/', [], $type, $fits), 'big')?->size);
        self::assertSame([], FormData::files(new Request('POST', '/', [], $type, $part($limit - strlen($part(0)) + 1))), 'over 8 MiB');
    }

    public function testAFileMadeFromContentsBehavesLikeAnUpload(): void
    {
        $file = UploadedFile::fromContents(self::PNG, 'pixel.png');

        self::assertSame(['pixel.png', 'application/octet-stream', strlen(self::PNG), \UPLOAD_ERR_OK], [$file->clientName, $file->clientMediaType, $file->size, $file->error]);
        self::assertSame('image/png', $file->mediaType());
        self::assertMatchesRegularExpression('#^[0-9a-f]{40}\.png$#', $path = $file->store($this->disk()));
        self::assertSame(self::PNG, $this->disk()->get($path));
    }

    /** @return array{name: string, full_path: string, type: string, tmp_name: string, error: int, size: int} */
    private function upload(string $name, string $type, string $contents): array
    {
        $path = tempnam($this->directory . '/tmp', 'up');
        self::assertIsString($path);
        file_put_contents($path, $contents);
        return ['name' => $name, 'full_path' => $name, 'type' => $type, 'tmp_name' => $path, 'error' => \UPLOAD_ERR_OK, 'size' => strlen($contents)];
    }

    /**
     * PHP's $_FILES layout of a bracketed field: every property an array of the same keys.
     *
     * @param array<array-key, array<string, int|string>> $files
     * @return array<string, array<array-key, int|string>>
     */
    private static function phpLayout(array $files): array
    {
        $layout = [];
        foreach ($files as $key => $file) {
            foreach ($file as $property => $value) {
                $layout[$property][$key] = $value;
            }
        }
        return $layout;
    }

    private function disk(): Disk
    {
        return new Disk('uploads', new Filesystem(new LocalFilesystemAdapter($this->directory . '/disk')));
    }

    private static function streamed(): Request
    {
        return new Request('POST', '/', [], ['content-type' => ['multipart/form-data; boundary=XQA']], '');
    }

    /** The same files as a raw multipart body, as the test client sends them. */
    private static function raw(): Request
    {
        $body = '';
        foreach ($_FILES as $field => $file) {
            \assert(is_array($file) && is_array($file['name']));
            foreach (array_keys($file['name']) as $key) {
                $name = is_int($key) ? "{$field}[]" : "{$field}[{$key}]";
                $tmp = $file['tmp_name'];
                $client = $file['name'][$key];
                \assert(is_array($tmp) && is_string($tmp[$key]) && is_string($client));
                $body .= "--XQA\r\nContent-Disposition: form-data; name=\"{$name}\"; filename=\"{$client}\"\r\n\r\n" . file_get_contents($tmp[$key]) . "\r\n";
            }
        }
        return new Request('POST', '/', [], ['content-type' => ['multipart/form-data; boundary=XQA']], $body . "--XQA--\r\n");
    }
}
