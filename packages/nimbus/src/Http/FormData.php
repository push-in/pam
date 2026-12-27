<?php

declare(strict_types=1);

namespace Nimbus\Http;

use Pam\Http\Request;

/**
 * The fields of a form body: urlencoded, the text parts of multipart/form-data, or a JSON object.
 *
 * PAM's server streams a multipart/form-data body to disk as it arrives and hands the request no
 * raw body: its text fields are in $_POST and its files in $_FILES, which the runtime sets for
 * each request and saves and restores around every fiber switch. With an empty body, a multipart
 * request's fields are read from there. A request that carries its raw body (the test client,
 * another server) is parsed from the body, and $_POST is never read for it.
 */
final class FormData
{
    private const int MAXIMUM_BODY_BYTES = 8 * 1024 * 1024;

    /** @return array<array-key, mixed> */
    public static function parse(Request $request): array
    {
        $body = $request->body();
        $type = strtolower($request->getHeader('content-type') ?? '');
        if ($body === '') {
            return str_starts_with($type, 'multipart/form-data') ? self::streamedMultipartFields() : [];
        }
        if (strlen($body) > self::MAXIMUM_BODY_BYTES) {
            return [];
        }
        if (str_starts_with($type, 'application/x-www-form-urlencoded')) {
            parse_str($body, $fields);
            return $fields;
        }
        if (str_starts_with($type, 'multipart/form-data')) {
            return self::multipart($body, $request->getHeader('content-type') ?? '');
        }
        if (str_contains($type, 'json')) {
            try {
                $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return [];
            }
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /**
     * The files of a multipart/form-data request, by field name: the files PAM's server streamed
     * to disk ($_FILES), or the file parts of a raw body (the test client, another server), up to
     * the same 8 MiB as the fields. A field named `photos[]` gives a list, `doc[front]` a map.
     *
     * @return array<array-key, UploadedFile|array<array-key, mixed>>
     */
    public static function files(Request $request): array
    {
        $type = strtolower($request->getHeader('content-type') ?? '');
        if (!str_starts_with($type, 'multipart/form-data')) {
            return [];
        }
        $body = $request->body();
        if ($body === '') {
            $files = [];
            foreach ($_FILES as $name => $file) {
                if (is_array($file)) {
                    $files[$name] = self::upload($file);
                }
            }
            return $files;
        }
        if (strlen($body) > self::MAXIMUM_BODY_BYTES) {
            return [];
        }
        $files = [];
        foreach (self::parts($body, $request->getHeader('content-type') ?? '') as [$headers, $value]) {
            if (preg_match('/content-disposition:\s*form-data;[^\r\n]*\bname="([^"]*)"[^\r\n]*\bfilename="([^"]*)"/i', $headers, $match) !== 1) {
                continue;
            }
            $mediaType = preg_match('/^content-type:\s*([^\r\n;]+)/im', $headers, $typeMatch) === 1 ? trim($typeMatch[1]) : 'application/octet-stream';
            self::assign($files, $match[1], UploadedFile::fromContents($value, $match[2], $mediaType));
        }
        return array_filter($files, static fn (mixed $file): bool => $file instanceof UploadedFile || is_array($file));
    }

    /** The single file of a field, or null (no such field, or the field holds several files). */
    public static function file(Request $request, string $name): ?UploadedFile
    {
        $file = self::files($request)[$name] ?? null;
        return $file instanceof UploadedFile ? $file : null;
    }

    /** A single text field of the form, or null. */
    public static function field(Request $request, string $name): ?string
    {
        $value = self::parse($request)[$name] ?? null;
        return is_string($value) ? $value : null;
    }

    /**
     * The text fields of a multipart body PAM's server already parsed: $_POST, as PHP reads a
     * form (bracketed names nest).
     *
     * @return array<array-key, mixed>
     */
    private static function streamedMultipartFields(): array
    {
        return $_POST;
    }

    /** @return array<string, string> */
    private static function multipart(string $body, string $type): array
    {
        $fields = [];
        foreach (self::parts($body, $type) as [$headers, $value]) {
            if (stripos($headers, 'filename=') !== false
                || preg_match('/content-disposition:\s*form-data;[^\r\n]*\bname="([^"]*)"/i', $headers, $name) !== 1) {
                continue;
            }
            $fields[$name[1]] = $value;
        }
        return $fields;
    }

    /** @return list<array{string, string}> The headers and the content of each part. */
    private static function parts(string $body, string $type): array
    {
        if (preg_match('/boundary="?([^";]+)"?/i', $type, $match) !== 1) {
            return [];
        }
        $parts = [];
        foreach (explode('--' . $match[1], $body) as $part) {
            $split = strpos($part, "\r\n\r\n");
            if ($split === false) {
                continue;
            }
            $value = substr($part, $split + 4);
            $parts[] = [substr($part, 0, $split), str_ends_with($value, "\r\n") ? substr($value, 0, -2) : $value];
        }
        return $parts;
    }

    /**
     * One $_FILES entry: a file, or the PHP layout of `name[]`/`name[key]` fields (every
     * property an array of the same keys), turned into a tree of files.
     *
     * @param array<array-key, mixed> $file
     * @return UploadedFile|array<array-key, mixed>
     */
    private static function upload(array $file): UploadedFile|array
    {
        if (!is_array($file['name'] ?? null)) {
            return UploadedFile::fromUpload($file);
        }
        $tree = [];
        foreach (array_keys($file['name']) as $key) {
            $entry = [];
            foreach (['name', 'full_path', 'type', 'tmp_name', 'error', 'size'] as $property) {
                $values = $file[$property] ?? null;
                if (is_array($values) && array_key_exists($key, $values)) {
                    $entry[$property] = $values[$key];
                }
            }
            $tree[$key] = self::upload($entry);
        }
        return $tree;
    }

    /** @param array<array-key, mixed> $files */
    private static function assign(array &$files, string $name, UploadedFile $file): void
    {
        $bracket = strpos($name, '[');
        if ($bracket === false || $bracket === 0 || !str_ends_with($name, ']')) {
            $files[$name] = $file;
            return;
        }
        preg_match_all('/\[([^\[\]]*)\]/', substr($name, $bracket), $keys);
        $node = &$files[substr($name, 0, $bracket)];
        foreach ($keys[1] as $key) {
            if (!is_array($node)) {
                $node = [];
            }
            if ($key === '') {
                $node[] = null;
                $node = &$node[array_key_last($node)];
            } else {
                $node = &$node[$key];
            }
        }
        $node = $file;
    }
}
