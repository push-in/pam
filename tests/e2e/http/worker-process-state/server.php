<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// What the XML extensions read remote documents with: a stream wrapper sees
// libxml_set_streams_context()'s context as $context, and this one serves a
// document whose text is that context's HTTP user agent.
final class XmlAgentSource
{
    /** @var resource|null */
    public $context;
    private string $document = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $agent = is_resource($this->context) ? stream_context_get_options($this->context)['http']['user_agent'] ?? 'none' : 'none';
        $this->document = '<agent>' . htmlspecialchars((string) $agent, ENT_XML1) . '</agent>';
        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr($this->document, 0, $count);
        $this->document = (string) substr($this->document, $count);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->document === '';
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return [];
    }

    /** @return array<string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0o100644];
    }
}

// An error handler whose destructor changes the state again: it runs when
// the end of the request releases the handler, after the restore.
final class ChangingErrorHandler
{
    public function __invoke(): bool
    {
        return true;
    }

    public function __destruct()
    {
        putenv('WORKER_REQUEST_ENV=destructor');
        set_error_handler(static fn (): bool => true);
    }
}

// An exception handler whose destructor installs an error handler: the end
// of the request releases both, and none of their objects outlives it.
final class LiveErrorHandler
{
    public static int $live = 0;

    public function __construct()
    {
        self::$live++;
    }

    public function __destruct()
    {
        self::$live--;
    }

    public function __invoke(): bool
    {
        return true;
    }
}

final class InstallingExceptionHandler
{
    public function __invoke(\Throwable $exception): void
    {
    }

    public function __destruct()
    {
        set_error_handler(new LiveErrorHandler());
    }
}

stream_wrapper_register('xmlagent', XmlAgentSource::class);

// Process state a request changes ends with it, back to what the bootstrap
// left (push-in/pam-team#1241). What the bootstrap set stays: a Dotenv
// PutenvAdapter's variables, a framework's error handler.
putenv('WORKER_BOOT_ENV=boot');
$_ENV['WORKER_BOOT_ENV'] = 'boot';
set_error_handler(static fn (): bool => false);
$bootHandler = set_error_handler(null);
restore_error_handler();
libxml_use_internal_errors(true);

$port = (int) (getenv('PAM_PORT') ?: 3000);
$bootDirectory = getcwd();
$otherDirectory = sys_get_temp_dir();
$state = static fn (): array => [
    'env' => getenv('WORKER_BOOT_ENV'),
    'request_env' => getenv('WORKER_REQUEST_ENV'),
    '_env' => $_ENV['WORKER_BOOT_ENV'] ?? null,
    '_env_request' => $_ENV['WORKER_REQUEST_ENV'] ?? null,
    'cwd' => getcwd(),
    'umask' => umask(),
    'libxml_errors' => count(libxml_get_errors()),
    'internal_errors' => libxml_use_internal_errors(),
    'xml_agent' => (string) simplexml_load_file('xmlagent://document'),
];
$boot = $state();
if ($bootDirectory === $otherDirectory) {
    throw new RuntimeException('the worker already runs in ' . $otherDirectory);
}

// The first five mt_rand() of seed 42, from an engine of its own.
$seed42 = (static function (): array {
    $engine = new Random\Engine\Mt19937(42);
    $draws = [];
    for ($index = 0; $index < 5; $index++) {
        $draws[] = unpack('V', $engine->generate())[1] >> 1;
    }
    return $draws;
})();

$handlerIsBoot = static function () use ($bootHandler): bool {
    $current = set_error_handler(null);
    restore_error_handler();
    return $current === $bootHandler;
};
$change = static function () use ($otherDirectory): void {
    putenv('WORKER_BOOT_ENV=request');
    putenv('WORKER_REQUEST_ENV=request');
    $_ENV['WORKER_BOOT_ENV'] = 'request';
    $_ENV['WORKER_REQUEST_ENV'] = 'request';
    chdir($otherDirectory);
    umask(0o077);
    set_error_handler(static fn (): bool => true);
    simplexml_load_string('<not-closed>');
    libxml_set_streams_context(stream_context_create(['http' => ['user_agent' => 'request']]));
};
$show = static fn (Response $response): Response => $response->json([
    'boot' => $state() === $boot,
    'handler' => $handlerIsBoot(),
]);

Server::create(static function (Request $request, Response $response) use ($show, $change, $state, $boot, $seed42): Response {
    switch ($request->path) {
        case '/show':
            return $show($response);
        case '/set':
            $change();
            return $show($response);
        case '/set-wait':
            // change the state, then stay suspended while other requests run
            $change();
            \Pam\Async\delay((int) $request->getQuery('ms', '500') / 1000);
            return $show($response);
        case '/destructor':
            set_error_handler(new ChangingErrorHandler());
            return $show($response);
        case '/exception-handler-destructor':
            set_exception_handler(new InstallingExceptionHandler());
            return $show($response);
        case '/live':
            gc_collect_cycles();
            return $response->json(['live' => LiveErrorHandler::$live]);
        case '/seed':
            mt_srand(42);
            return $response->json(['seeded' => true]);
        case '/draw':
            $draws = [];
            for ($index = 0; $index < 5; $index++) {
                $draws[] = mt_rand();
            }
            return $response->json(['seed42' => $draws === $seed42]);
        case '/seed42-check':
            // the oracle of /draw: a seeded generator gives exactly $seed42
            mt_srand(42);
            $draws = [];
            for ($index = 0; $index < 5; $index++) {
                $draws[] = mt_rand();
            }
            return $response->json(['seed42' => $draws === $seed42]);
    }
    return $response->status(404)->send('not found');
})->listen($port);
