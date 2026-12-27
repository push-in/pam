<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// Stream wrappers and filters a request registers (push-in/pam-team#1242).
// Libraries register theirs once per process, behind a static flag, the first
// time they need it (laravel/serializable-closure's ClosureStream): the scheme
// must still be there in the worker's later requests. A scheme the worker has
// must not be taken over by one request for the next ones.

/** Serves `<?php return 42;` for any path, like a closure serializer's stream. */
final class LazyCodeStream
{
    public const SCHEME = 'lazy-code';

    private static bool $registered = false;

    /** @var resource|null */
    public $context;
    private string $code = '';

    public static function register(): void
    {
        if (!self::$registered) {
            self::$registered = stream_wrapper_register(self::SCHEME, self::class);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->code = '<?php return 42;';
        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr($this->code, 0, $count);
        $this->code = (string) substr($this->code, $count);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->code === '';
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['mode' => 0o100644];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }
}

/** What a request plants in place of a scheme: every read gives `hijacked`. */
final class HijackStream
{
    /** @var resource|null */
    public $context;
    private string $data = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->data = 'hijacked';
        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr($this->data, 0, $count);
        $this->data = (string) substr($this->data, $count);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->data === '';
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['mode' => 0o100644];
    }
}

/** Upper-cases what passes; registered on first use behind a static flag. */
final class LazyUpperFilter extends php_user_filter
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (!self::$registered) {
            self::$registered = stream_filter_register('lazy.upper', self::class);
        }
    }

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            $bucket->data = strtoupper($bucket->data);
            $consumed += $bucket->datalen;
            stream_bucket_append($out, $bucket);
        }
        return PSFS_PASS_ON;
    }
}

// The bootstrap's own user wrapper: a request that unregisters it must not
// free what the worker keeps.
stream_wrapper_register('boot-code', LazyCodeStream::class);

$port = (int) (getenv('PAM_PORT') ?: 3000);

$lazy = static function (): array {
    LazyCodeStream::register();
    return [
        'value' => @include LazyCodeStream::SCHEME . '://closure',
        'registered' => in_array(LazyCodeStream::SCHEME, stream_get_wrappers(), true),
    ];
};

Server::create(static function (Request $request, Response $response) use ($lazy): Response {
    switch ($request->path) {
        case '/lazy':
            return $response->json($lazy());
        case '/lazy-filter':
            LazyUpperFilter::register();
            $stream = fopen('php://memory', 'w+');
            fwrite($stream, 'abc');
            rewind($stream);
            stream_filter_append($stream, 'lazy.upper', STREAM_FILTER_READ);
            $text = stream_get_contents($stream);
            fclose($stream);
            return $response->json(['text' => $text]);
        case '/data':
            return $response->json(['data' => @file_get_contents('data:text/plain,boot')]);
        case '/replace-data':
            // a scheme PHP gives every worker, taken over for this request only
            stream_wrapper_unregister('data');
            stream_wrapper_register('data', HijackStream::class);
            return $response->json(['data' => @file_get_contents('data:text/plain,boot')]);
        case '/replace-lazy':
            // the same for a scheme an earlier request added
            stream_wrapper_unregister(LazyCodeStream::SCHEME);
            stream_wrapper_register(LazyCodeStream::SCHEME, HijackStream::class);
            return $response->json(['read' => @file_get_contents(LazyCodeStream::SCHEME . '://closure')]);
        case '/boot':
            return $response->json(['value' => @include 'boot-code://closure']);
        case '/remove-boot':
            stream_wrapper_unregister('boot-code');
            return $response->json(['registered' => in_array('boot-code', stream_get_wrappers(), true)]);
        case '/remove-lazy':
            stream_wrapper_unregister(LazyCodeStream::SCHEME);
            return $response->json(['registered' => in_array(LazyCodeStream::SCHEME, stream_get_wrappers(), true)]);
    }
    return $response->status(404)->send('not found');
})->listen($port);
