<?php

declare(strict_types=1);

namespace Nimbus\Http;

use Nimbus\Storage\Disk;

/**
 * A file of a multipart/form-data request (`FormData::file()`). PAM's server streams it to a
 * temporary file that lives until the end of the request, so keep it with `store()` before the
 * handler returns.
 *
 * The client's file name and media type are whatever the client sent: show them, never trust
 * them. `mediaType()` reads the type from the content, and `store()` names the file itself.
 */
final class UploadedFile
{
    /** Extensions `store()` gives a generated name, by detected media type. */
    private const array EXTENSIONS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/json' => 'json',
        'application/zip' => 'zip',
    ];

    private ?string $detected = null;

    private function __construct(
        public readonly string $clientName,
        public readonly string $clientMediaType,
        public readonly int $size,
        public readonly int $error,
        private readonly ?string $path,
        private readonly ?string $contents,
    ) {
    }

    /** A file with the given content, as the test client or a raw request body carries it. */
    public static function fromContents(string $contents, string $clientName, string $clientMediaType = 'application/octet-stream'): self
    {
        return new self($clientName, $clientMediaType, strlen($contents), \UPLOAD_ERR_OK, null, $contents);
    }

    /**
     * One entry of `$_FILES` as PAM's server (or PHP) fills it.
     *
     * @param array<array-key, mixed> $file
     * @internal Called by FormData.
     */
    public static function fromUpload(array $file): self
    {
        $error = is_int($file['error'] ?? null) ? $file['error'] : \UPLOAD_ERR_NO_FILE;
        $path = is_string($file['tmp_name'] ?? null) && $file['tmp_name'] !== '' ? $file['tmp_name'] : null;
        if ($path === null && $error === \UPLOAD_ERR_OK) {
            $error = \UPLOAD_ERR_NO_FILE;
        }
        return new self(
            is_string($file['name'] ?? null) ? $file['name'] : '',
            is_string($file['type'] ?? null) ? $file['type'] : '',
            is_int($file['size'] ?? null) ? max(0, $file['size']) : 0,
            $error,
            $path,
            null,
        );
    }

    /** The upload arrived whole (no size limit hit, no partial upload, a file was chosen). */
    public function isValid(): bool
    {
        return $this->error === \UPLOAD_ERR_OK;
    }

    /**
     * The media type read from the content (`finfo`), such as `image/png`; a `.png` that holds
     * HTML is `text/html`. `application/octet-stream` when the content says nothing.
     */
    public function mediaType(): string
    {
        if ($this->detected !== null) {
            return $this->detected;
        }
        $this->assertValid();
        if (!class_exists(\finfo::class)) {
            throw new \LogicException('UploadedFile::mediaType() needs the fileinfo extension.');
        }
        $info = new \finfo(\FILEINFO_MIME_TYPE);
        $type = $this->path !== null ? $info->file($this->path) : $info->buffer((string) $this->contents);
        return $this->detected = is_string($type) && $type !== '' ? $type : 'application/octet-stream';
    }

    /** The whole content; for large files prefer `stream()` or `store()`. */
    public function contents(): string
    {
        $this->assertValid();
        if ($this->contents !== null) {
            return $this->contents;
        }
        $contents = file_get_contents((string) $this->path);
        if ($contents === false) {
            throw new \RuntimeException('The uploaded file could not be read.');
        }
        return $contents;
    }

    /** @return resource A new read stream at the start of the content. */
    public function stream()
    {
        $this->assertValid();
        $stream = $this->path !== null ? fopen($this->path, 'rb') : fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('The uploaded file could not be opened.');
        }
        if ($this->contents !== null) {
            fwrite($stream, $this->contents);
            rewind($stream);
        }
        return $stream;
    }

    /**
     * Writes the file to the disk under `$directory` with a random name and the extension of
     * its detected type (`.bin` for other types), and returns the path. The client's name is
     * never part of the path.
     */
    public function store(Disk $disk, string $directory = ''): string
    {
        $name = bin2hex(random_bytes(20)) . '.' . (self::EXTENSIONS[$this->mediaType()] ?? 'bin');
        $directory = trim($directory, '/');
        $path = $directory === '' ? $name : $directory . '/' . $name;
        $stream = $this->stream();
        try {
            $disk->writeStream($path, $stream);
        } finally {
            fclose($stream);
        }
        return $path;
    }

    private function assertValid(): void
    {
        if (!$this->isValid()) {
            throw new \LogicException("The upload {$this->clientName} failed (error {$this->error}).");
        }
    }
}
