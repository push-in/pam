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
     * A raw body is read with PHP's own limits: at most `max_file_uploads` files (later ones are
     * skipped; an empty file input does not count), at most `max_multipart_body_parts` parts, and
     * a field nested deeper than `max_input_nesting_level` is dropped.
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
        $uploads = self::iniLimit('max_file_uploads', 20);
        foreach (self::parts($body, $request->getHeader('content-type') ?? '') as [$headers, $value]) {
            [$name, $filename] = self::disposition($headers);
            if ($name === null || $filename === null || self::tooDeep($name)) {
                continue;
            }
            if ($filename === '') {
                // A file input left empty: browsers send the part with an empty file name, and PHP
                // (or PAM's server) reports it as "no file", whatever the part holds.
                self::assign($files, $name, UploadedFile::fromUpload(['name' => '', 'error' => \UPLOAD_ERR_NO_FILE]));
                continue;
            }
            if ($uploads-- <= 0) {
                continue;
            }
            $mediaType = preg_match('/^content-type:\s*([^\r\n;]+)/im', $headers, $typeMatch) === 1 ? trim($typeMatch[1]) : 'application/octet-stream';
            self::assign($files, $name, UploadedFile::fromContents($value, $filename, $mediaType));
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
            [$name, $filename] = self::disposition($headers);
            if ($name !== null && $filename === null) {
                $fields[$name] = $value;
            }
        }
        return $fields;
    }

    /**
     * The `name` and `filename` of a part's `Content-Disposition: form-data` header, in any
     * order, quoted (a backslash escapes a quote) or bare; null when absent.
     *
     * @return array{?string, ?string}
     */
    private static function disposition(string $headers): array
    {
        if (preg_match('/^content-disposition:\s*form-data\s*(;[^\r\n]*)/im', $headers, $header) !== 1) {
            return [null, null];
        }
        preg_match_all('/;\s*([a-z0-9_*-]+)\s*=\s*(?:"([^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+)"|([^;\s"]*+))/i', $header[1], $parameters, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $found = ['name' => null, 'filename' => null];
        foreach ($parameters as $parameter) {
            $key = strtolower($parameter[1]);
            if (array_key_exists($key, $found) && $found[$key] === null) {
                $found[$key] = $parameter[3] ?? str_replace(['\\"', '\\\\'], ['"', '\\'], $parameter[2] ?? '');
            }
        }
        return [$found['name'], $found['filename']];
    }

    /**
     * The headers and the content of each part, each cut once from the body (no copy of the
     * whole body per part), up to PHP's `max_multipart_body_parts` (by default `max_input_vars`
     * plus `max_file_uploads`).
     *
     * @return list<array{string, string}>
     */
    private static function parts(string $body, string $type): array
    {
        if (preg_match('/boundary="?([^";]+)"?/i', $type, $match) !== 1) {
            return [];
        }
        $delimiter = '--' . $match[1];
        $limit = (int) ini_get('max_multipart_body_parts');
        if ($limit < 0) {
            $limit = self::iniLimit('max_input_vars', 1000) + self::iniLimit('max_file_uploads', 20);
        }
        $parts = [];
        $offset = strpos($body, $delimiter);
        while ($offset !== false && count($parts) < $limit) {
            $start = $offset + strlen($delimiter);
            $next = strpos($body, $delimiter, $start);
            $end = $next === false ? strlen($body) : $next;
            $split = strpos($body, "\r\n\r\n", $start);
            if ($split !== false && $split < $end) {
                $valueStart = $split + 4;
                if ($end - $valueStart >= 2 && substr_compare($body, "\r\n", $end - 2, 2) === 0) {
                    $end -= 2;
                }
                $parts[] = [substr($body, $start, $split - $start), substr($body, $valueStart, $end - $valueStart)];
            }
            $offset = $next;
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

    /**
     * Whether a bracketed name nests deeper than `max_input_nesting_level`: PHP drops such a field
     * (a tree that deep would overflow the stack when it is freed).
     */
    private static function tooDeep(string $name): bool
    {
        $level = (int) ini_get('max_input_nesting_level');
        return substr_count($name, '[') > ($level > 0 ? $level : 64);
    }

    private static function iniLimit(string $option, int $default): int
    {
        $value = ini_get($option);
        return $value === false || $value === '' ? $default : max(0, (int) $value);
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
