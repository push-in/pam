<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// A user stream wrapper of the bootstrap that a request unregisters
// (push-in/pam-team#1300, after #1242). The worker holds a reference to its
// resource and puts it back for the later requests. On a PHP where it cannot
// hold one (a build with PAMC_TEST_UNKNOWN_STREAM_FACTORY=1, see check.sh),
// the scheme stays removed instead of coming back as a dangling pointer.

/** Serves `<?php return 42;` for any path. */
final class BootCodeStream
{
    /** @var resource|null */
    public $context;
    private string $code = '';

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

/** What a request plants in place of a scheme: `<?php return 'hijacked';`. */
final class HijackCodeStream
{
    /** @var resource|null */
    public $context;
    private string $code = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->code = "<?php return 'hijacked';";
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

stream_wrapper_register('boot-code', BootCodeStream::class);
stream_wrapper_register('boot-swap', BootCodeStream::class);

/** @return array{pid: int|false, registered: bool, value: mixed} */
$read = static function (string $scheme): array {
    $registered = in_array($scheme, stream_get_wrappers(), true);
    return ['pid' => getmypid(), 'registered' => $registered, 'value' => $registered ? include $scheme . '://x' : null];
};

Server::create(static function (Request $request, Response $response) use ($read): Response {
    return match ($request->path) {
        '/boot' => $response->json($read('boot-code')),
        '/remove-boot' => $response->json([
            'pid' => getmypid(),
            'removed' => stream_wrapper_unregister('boot-code'),
        ]),
        '/swap' => $response->json($read('boot-swap')),
        '/replace-swap' => $response->json([
            'pid' => getmypid(),
            'replaced' => stream_wrapper_unregister('boot-swap') && stream_wrapper_register('boot-swap', HijackCodeStream::class),
            'value' => include 'boot-swap://x',
        ]),
        default => $response->status(404)->send('not found'),
    };
})->listen((int) getenv('PAM_PORT'));
