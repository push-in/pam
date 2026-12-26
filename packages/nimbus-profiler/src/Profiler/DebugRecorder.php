<?php

declare(strict_types=1);

namespace Nimbus\Profiler;

use Nimbus\Database\EntityFields;
use Nimbus\Lifecycle\RequestLifecycleObserver;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * Keeps the debug panel's entries in a bounded in-memory ring per worker: requests (through
 * the MemoryProfiler), queries, jobs, exceptions, mails and outgoing HTTP calls, each
 * linked to the request being profiled in the same Fiber. Secrets in headers and bodies
 * are masked and bodies truncated.
 */
final class DebugRecorder implements RequestLifecycleObserver
{
    private const int MAXIMUM_BODY_BYTES = 4_096;

    /** The key that tells how many form fields past max_input_vars were left out. */
    private const string OMITTED = '…';

    private const array SENSITIVE = ['authorization', 'cookie', 'set-cookie', 'x-api-key', 'x-csrf-token', 'x-xsrf-token', 'proxy-authorization'];

    /** Masked by substring; the secret names of the admin and the audit log apply too (secretField()). */
    private const string SENSITIVE_FIELDS = '/pass(word)?|secret|token|api[_-]?key|credit|card|cvv|ssn|authorization|recovery[_-]?codes?/i';

    /** @var array<string, DebugEntry> */
    private array $entries = [];

    private readonly MemoryProfiler $profiler;

    /** @param list<string> $ignoredPrefixes Paths that are not recorded, such as the panel itself. */
    public function __construct(
        private readonly int $maximumEntries = 1_000,
        private array $ignoredPrefixes = [],
    ) {
        if ($maximumEntries < 1 || $maximumEntries > 100_000) {
            throw new \InvalidArgumentException('Debug entry capacity must be between 1 and 100,000.');
        }
        $this->profiler = new MemoryProfiler(ProfilerMode::Development, min(10_000, $maximumEntries));
    }

    public function profiler(): MemoryProfiler
    {
        return $this->profiler;
    }

    public function ignore(string $prefix): self
    {
        $this->ignoredPrefixes[] = $prefix;
        return $this;
    }

    public function starting(Request $request): void
    {
        if (!$this->ignored($request->path)) {
            $this->profiler->starting($request);
        }
    }

    public function finished(Request $request, Response $response, ?\Throwable $failure): void
    {
        $token = $this->profiler->currentToken();
        if ($token === null) {
            return;
        }
        if ($failure !== null) {
            $this->exception($failure);
        }
        $this->profiler->finished($request, $response, $failure);
        $profile = $this->profiler->find($token);
        $headers = [];
        $contentType = null;
        foreach ($request->headers() as $name => $values) {
            $headers[$name] = in_array(strtolower($name), self::SENSITIVE, true) ? '********' : implode(', ', $values);
            if (strtolower($name) === 'content-type') {
                $contentType = $values[0] ?? null;
            }
        }
        $this->record(DebugEntryType::Request, [
            'method' => $request->method,
            'path' => $request->path,
            'query' => self::mask($request->query()),
            'headers' => $headers,
            'body' => $request->body() === '' && self::isMultipart($contentType)
                ? self::streamedMultipart()
                : self::body($request->body(), $contentType),
            'status' => $profile?->statusCode,
            'duration_ms' => $profile?->durationMilliseconds,
            'memory_bytes' => $profile?->memoryDeltaBytes,
            'exception' => $failure === null ? null : $failure::class,
        ], $token);
    }

    public function query(string $sql, float $milliseconds): void
    {
        $this->record(DebugEntryType::Query, ['sql' => $sql, 'duration_ms' => round($milliseconds, 3)]);
    }

    public function exception(\Throwable $error): void
    {
        $this->record(DebugEntryType::Exception, [
            'class' => $error::class,
            'message' => $error->getMessage(),
            'file' => $error->getFile(),
            'line' => $error->getLine(),
            'trace' => self::trace($error),
        ]);
    }

    /**
     * The first 30 frames like getTraceAsString(), without their arguments: the PAM runtime
     * keeps them (zend.exception_ignore_args=0), and a password or token passed to the
     * failing call would land in the panel unmasked.
     *
     * @return list<string>
     */
    private static function trace(\Throwable $error): array
    {
        $lines = [];
        foreach (array_slice($error->getTrace(), 0, 30) as $index => $frame) {
            $location = isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')' : '[internal function]';
            $lines[] = '#' . $index . ' ' . $location . ': ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '()';
        }
        if (count($lines) < 30) {
            $lines[] = '#' . count($lines) . ' {main}';
        }
        return $lines;
    }

    /** @param array<string, mixed> $data */
    public function job(string $event, object $job, array $data = []): void
    {
        $this->record(DebugEntryType::Job, ['event' => $event, 'class' => $job::class] + $data);
    }

    /**
     * @param list<string> $to
     */
    public function mail(string $subject, array $to, ?string $text): void
    {
        $this->record(DebugEntryType::Mail, ['subject' => $subject, 'to' => $to, 'text' => self::body($text ?? '')]);
    }

    /** @param array<string, mixed> $data */
    public function http(array $data): void
    {
        $this->record(DebugEntryType::Http, $data);
    }

    /** @param array<string, mixed> $data */
    public function record(DebugEntryType $type, array $data, ?string $token = null): DebugEntry
    {
        $entry = new DebugEntry(bin2hex(random_bytes(8)), $type, $token ?? $this->profiler->currentToken(), microtime(true), $data);
        $this->entries[$entry->id] = $entry;
        while (count($this->entries) > $this->maximumEntries && ($oldest = array_key_first($this->entries)) !== null) {
            unset($this->entries[$oldest]);
        }
        return $entry;
    }

    /** @return list<DebugEntry> Newest first. */
    public function entries(?DebugEntryType $type = null, ?string $requestToken = null, int $limit = 100): array
    {
        $limit = max(1, min(1_000, $limit));
        $entries = [];
        foreach (array_reverse($this->entries) as $entry) {
            if (($type === null || $entry->type === $type) && ($requestToken === null || $entry->requestToken === $requestToken)) {
                $entries[] = $entry;
                if (count($entries) >= $limit) {
                    break;
                }
            }
        }
        return $entries;
    }

    public function find(string $id): ?DebugEntry
    {
        return $this->entries[$id] ?? null;
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    private function ignored(string $path): bool
    {
        foreach ($this->ignoredPrefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, rtrim($prefix, '/') . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * JSON, urlencoded and multipart form bodies as their fields, with secret fields masked and
     * long values truncated; an uploaded file as its name, type and size, never its content;
     * other bodies truncated.
     */
    private static function body(string $body, ?string $contentType = null): mixed
    {
        if ($body === '') {
            return null;
        }
        $mediaType = $contentType === null ? '' : strtolower(trim(explode(';', $contentType, 2)[0]));
        if ($mediaType === 'application/x-www-form-urlencoded') {
            return self::mask(self::formFields(explode('&', $body)));
        }
        if ($mediaType === 'multipart/form-data') {
            return self::multipart($body, (string) $contentType);
        }
        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return self::mask($decoded);
            }
        } catch (\JsonException) {
        }
        return self::truncate($body);
    }

    /**
     * The fields of `name=value` pairs, as PHP reads a form. Past max_input_vars, parse_str()
     * warns on every request and drops the rest, so only that many pairs are read and the
     * number left out is reported.
     *
     * @param list<string> $pairs
     * @return array<array-key, mixed>
     */
    private static function formFields(array $pairs): array
    {
        $pairs = array_values(array_filter($pairs, static fn (string $pair): bool => $pair !== ''));
        $limit = max(1, (int) ini_get('max_input_vars'));
        parse_str(implode('&', array_slice($pairs, 0, $limit)), $fields);
        if (count($pairs) > $limit) {
            $fields[self::OMITTED] = (count($pairs) - $limit) . ' more fields not recorded';
        }
        return $fields;
    }

    /** @return array<array-key, mixed>|string */
    private static function multipart(string $body, string $contentType): array|string
    {
        if (preg_match('/;\s*boundary\s*=\s*(?:"([^"]{1,70})"|([^\s;"]{1,70}))/i', $contentType, $match) !== 1) {
            // Without the boundary the parts cannot be told apart: never record the raw body.
            return '[multipart body without a boundary, not recorded]';
        }
        $delimiter = '--' . ($match[1] !== '' ? $match[1] : $match[2]);
        $pairs = [];
        $files = [];
        foreach (array_slice(explode($delimiter, $body), 1) as $part) {
            if (str_starts_with($part, '--')) {
                break; // the closing delimiter
            }
            $part = (string) preg_replace('/^\r?\n/', '', $part, 1);
            $split = preg_split('/\r?\n\r?\n/', $part, 2);
            if ($split === false || count($split) !== 2) {
                continue;
            }
            [$head, $content] = $split;
            $content = (string) preg_replace('/\r?\n$/', '', $content, 1);
            if (preg_match('/^content-disposition:[^\r\n]*;\s*name="([^"]*)"/im', $head, $name) !== 1) {
                continue;
            }
            if (preg_match('/^content-disposition:[^\r\n]*;\s*filename="([^"]*)"/im', $head, $file) === 1) {
                $type = preg_match('/^content-type:\s*([^\r\n;]+)/im', $head, $mime) === 1 ? trim($mime[1]) : null;
                $files[$name[1]] = ['file' => $file[1], 'type' => $type, 'size' => strlen($content)];
                continue;
            }
            $pairs[] = rawurlencode($name[1]) . '=' . rawurlencode($content);
        }
        // Bracketed names (user[password]) nest as they do in $_POST.
        $pairs = array_map(static fn (string $pair): string => str_replace(['%5B', '%5D'], ['[', ']'], $pair), $pairs);
        return self::mask(self::formFields($pairs) + $files);
    }

    private static function isMultipart(?string $contentType): bool
    {
        return $contentType !== null && strtolower(trim(explode(';', $contentType, 2)[0])) === 'multipart/form-data';
    }

    /**
     * A multipart body PAM's server streamed to disk: the request has no raw body, and its
     * fields and files are this request's $_POST and $_FILES (the runtime restores them around
     * every fiber switch). Recorded as a buffered multipart body is: fields masked, files as
     * their name, type and size.
     *
     * @return array<array-key, mixed>
     */
    private static function streamedMultipart(): array
    {
        $files = [];
        foreach ($_FILES as $field => $upload) {
            if (is_array($upload)) {
                $files[$field] = self::uploadedFile($upload['name'] ?? '', $upload['type'] ?? null, $upload['size'] ?? 0);
            }
        }
        return self::mask($_POST + $files);
    }

    /**
     * One $_FILES entry, or the tree of a bracketed field (`photos[]`), as name, type and size.
     *
     * @return array<array-key, mixed>
     */
    private static function uploadedFile(mixed $name, mixed $type, mixed $size): array
    {
        if (is_array($name)) {
            $files = [];
            foreach ($name as $key => $nested) {
                $files[$key] = self::uploadedFile(
                    $nested,
                    is_array($type) ? ($type[$key] ?? null) : null,
                    is_array($size) ? ($size[$key] ?? 0) : 0,
                );
            }
            return $files;
        }
        return [
            'file' => is_string($name) ? $name : '',
            'type' => is_string($type) && $type !== '' ? $type : null,
            'size' => is_int($size) ? $size : 0,
        ];
    }

    private static function truncate(string $value): string
    {
        return strlen($value) > self::MAXIMUM_BODY_BYTES ? substr($value, 0, self::MAXIMUM_BODY_BYTES) . '...' : $value;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function mask(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && self::secretField($key)) {
                $data[$key] = '********';
            } elseif (is_array($value)) {
                $data[$key] = self::mask($value);
            } elseif (is_string($value)) {
                $data[$key] = self::truncate($value);
            }
        }
        return $data;
    }

    /**
     * Whether a field or key holds a credential: SENSITIVE_FIELDS, or the rule of the admin
     * panel and of the audit log, EntityFields::isSecretName() (`privateKey`, `seedPhrase`,
     * `otpCode`, `pin`, `backupCodes`). Without that method (pushinbr/nimbus before 0.8.9),
     * the exact names of EntityFields::isSecret(), as before.
     */
    private static function secretField(string $key): bool
    {
        if (preg_match(self::SENSITIVE_FIELDS, $key) === 1) {
            return true;
        }
        // @phpstan-ignore function.alreadyNarrowedType (true with the monorepo core, false before 0.8.9)
        return method_exists(EntityFields::class, 'isSecretName') ? EntityFields::isSecretName($key) : EntityFields::isSecret($key);
    }
}
