<?php

declare(strict_types=1);

/*
 * Process state a request can change, and whether the next request of the
 * same worker still sees it (push-in/pam-team#1233).
 *
 * Each probe has a `set`, run by request A, and a `get`, run before A (boot)
 * and by request B. Under a SAPI that runs one PHP request per HTTP request
 * (`php -S`, PHP-FPM), B reads the boot value for every probe: that is the
 * oracle (oracle.php). `expect` is what B reads on `pam start`:
 *
 * - `clean`: the boot value, as under php -S;
 * - `defect #N`: A's value; a known leak with its board card. The matrix fails
 *   when the leak is gone, so the fix removes the marker;
 * - `design`: A's value, on purpose, as in the FrankenPHP worker mode and
 *   Laravel Octane (classes, statics, globals, autoloaders and INI directives
 *   other than the time limit live with the worker, ADR 0055);
 * - `process`: A's value, under php -S too: state of the process that PHP
 *   itself does not reset between requests, so a PHP-FPM child keeps it as well.
 *
 * `requires` names the extension a probe needs.
 *
 * A get returns a string. A get must not change the state it reads, and a set
 * must change what its get returns (the matrix checks it), or the probe proves
 * nothing.
 */

final class MatrixProbeStatic
{
    public static string $value = 'boot';
}

final class MatrixProbeWrapper
{
    /** @var resource|null */
    public $context;
}

final class MatrixProbeFilter extends php_user_filter
{
}

/*
 * The XML extensions open remote documents with libxml_set_streams_context()'s
 * context, and a stream wrapper sees it as $context: this one serves a
 * document whose text is the context's HTTP user agent.
 */
final class MatrixProbeXmlSource
{
    /** @var resource|null */
    public $context;
    private string $document = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $options = is_resource($this->context) ? stream_context_get_options($this->context) : [];
        $agent = $options['http']['user_agent'] ?? 'none';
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

if (!in_array('matrixxml', stream_get_wrappers(), true)) {
    stream_wrapper_register('matrixxml', MatrixProbeXmlSource::class);
}

final class MatrixProbeReleased
{
    public function __construct(private readonly string $marker)
    {
    }

    public function __destruct()
    {
        @touch($this->marker);
    }
}

function matrix_probe_error_handler(int $errno, string $errstr): bool
{
    return false;
}

/*
 * An error handler that does something when PHP releases it: at the end of
 * its request, as php -S does, or later. What it does then (an outgoing HTTP
 * call, an error) is state of no request.
 */
final class MatrixProbeReleaseAction
{
    public function __construct(private readonly Closure $action)
    {
    }

    public function __invoke(): bool
    {
        return false;
    }

    public function __destruct()
    {
        ($this->action)();
    }
}

/** $value, plus whether the current error handler is a MatrixProbeReleaseAction (not released yet). */
function matrix_probe_with_release_handler(string $value): string
{
    $current = set_error_handler(null);
    restore_error_handler();
    return $current instanceof MatrixProbeReleaseAction ? "$value + handler" : $value;
}

/** The probe's header among the last outgoing HTTP response's headers, or `none`. */
function matrix_probe_upstream_header(): string
{
    $headers = http_get_last_response_headers();
    return $headers === null ? 'none' : implode('|', preg_grep('/^X-Upstream-Probe:/i', $headers));
}

function matrix_probe_exception_handler(Throwable $exception): void
{
}

function matrix_probe_signal(int $signal): void
{
}

function matrix_probe_autoload(string $class): void
{
}

function matrix_probe_dir(): string
{
    $dir = getenv('MATRIX_DIR');
    if (!is_string($dir) || $dir === '') {
        throw new RuntimeException('MATRIX_DIR is not set');
    }
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    return $dir;
}

/** Callables have no stable string form: name the probe's own, describe the rest. */
function matrix_probe_describe(mixed $callable): string
{
    return match (true) {
        $callable === null => 'none',
        is_string($callable) => $callable,
        is_int($callable) => 'signal:' . $callable,
        default => get_debug_type($callable),
    };
}

/**
 * A callback the probe registered and PHP keeps: `none` before it is
 * registered and once PHP released it (its marker file exists), `held` while
 * PHP keeps it.
 */
function matrix_probe_held(string $name): string
{
    $dir = matrix_probe_dir();
    if (!is_file("$dir/$name.registered") || is_file("$dir/$name.released")) {
        return 'none';
    }
    return 'held';
}

/**
 * Whether $draw is one of the first draws of mt_rand() after mt_srand($seed),
 * computed without touching the global generator. Every get draws once, so
 * request B sees a later draw than the first.
 */
function matrix_probe_seeded(int $draw, int $seed): bool
{
    $engine = new Random\Engine\Mt19937($seed);
    for ($i = 0; $i < 16; $i++) {
        if ($draw === unpack('V', $engine->generate())[1] >> 1) {
            return true;
        }
    }
    return false;
}

/** URL of matrix.py's upstream server, whose port each call passes as `?upstream=`. */
function matrix_probe_upstream(): string
{
    $port = filter_var($_GET['upstream'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    if ($port === false) {
        throw new RuntimeException('no ?upstream= port');
    }
    return "http://127.0.0.1:$port/";
}

/** A locale other than the current one for $category, or null when none is installed. */
function matrix_probe_other_locale(int $category): ?string
{
    $current = setlocale($category, '0');
    foreach (['C', 'C.UTF-8', 'en_US.UTF-8', 'POSIX'] as $candidate) {
        if ($candidate !== $current && setlocale($category, $candidate) === $candidate) {
            setlocale($category, $current);
            return $candidate;
        }
    }
    return null;
}

/** @return array<string, array{set: callable(): void, get: callable(): string, expect: string, requires?: string}> */
function matrix_probes(): array
{
    return [
        // INI directives live with the worker, as in FrankenPHP's (#1495, ADR
        // 0055): a service built in the first request sets them once.
        'error_reporting' => [
            'set' => static fn () => error_reporting(E_ERROR),
            'get' => static fn () => (string) error_reporting(),
            'expect' => 'design',
        ],
        'display_errors' => [
            'set' => static fn () => ini_set('display_errors', ini_get('display_errors') === '1' ? '0' : '1'),
            'get' => static fn () => (string) ini_get('display_errors'),
            'expect' => 'design',
        ],
        // Only the time limit ends with its request (#1210), so the CPU time
        // of one request never stops another.
        'set_time_limit' => [
            'set' => static fn () => set_time_limit(77),
            'get' => static fn () => (string) ini_get('max_execution_time'),
            'expect' => 'clean',
        ],
        // ignore_user_abort and zend.enable_gc (gc_disable()) are directives too.
        'ignore_user_abort' => [
            'set' => static fn () => ignore_user_abort(!ignore_user_abort()),
            'get' => static fn () => (string) ignore_user_abort(),
            'expect' => 'design',
        ],
        'gc_disable' => [
            'set' => static fn () => gc_disable(),
            'get' => static fn () => gc_enabled() ? 'enabled' : 'disabled',
            'expect' => 'design',
        ],

        // Engine and extension state PHP resets when a request ends.
        'set_error_handler' => [
            'set' => static fn () => set_error_handler('matrix_probe_error_handler'),
            'get' => static function (): string {
                $current = set_error_handler(null);
                restore_error_handler();
                return matrix_probe_describe($current);
            },
            'expect' => 'clean',
        ],
        'set_exception_handler' => [
            'set' => static fn () => set_exception_handler('matrix_probe_exception_handler'),
            'get' => static function (): string {
                $current = set_exception_handler(null);
                restore_exception_handler();
                return matrix_probe_describe($current);
            },
            'expect' => 'clean',
        ],
        'error_get_last' => [
            'set' => static fn () => @trigger_error('matrix probe', E_USER_NOTICE),
            'get' => static fn () => (string) (error_get_last()['message'] ?? ''),
            'expect' => 'clean',
        ],
        'umask' => [
            'set' => static fn () => umask(umask() === 0o077 ? 0o027 : 0o077),
            'get' => static fn () => sprintf('%04o', umask()),
            'expect' => 'clean',
        ],
        'chdir' => [
            'set' => static fn () => chdir(matrix_probe_dir()),
            'get' => static fn () => (string) getcwd(),
            'expect' => 'clean',
        ],
        'putenv' => [
            'set' => static fn () => putenv('MATRIX_PROBE_ENV=leaked'),
            'get' => static fn () => (string) getenv('MATRIX_PROBE_ENV'),
            'expect' => 'clean',
        ],
        // A fixed seed in one request makes the next requests' mt_rand(),
        // rand(), shuffle(), str_shuffle() and array_rand() predictable.
        'mt_srand' => [
            'set' => static fn () => mt_srand(42),
            'get' => static fn () => matrix_probe_seeded(mt_rand(), 42) ? 'seed 42' : 'random',
            'expect' => 'clean',
        ],
        'srand' => [
            'set' => static fn () => srand(7),
            'get' => static fn () => matrix_probe_seeded(rand(), 7) ? 'seed 7' : 'random',
            'expect' => 'clean',
        ],
        'libxml_use_internal_errors' => [
            'set' => static fn () => libxml_use_internal_errors(!libxml_use_internal_errors()),
            'get' => static fn () => libxml_use_internal_errors() ? 'internal' : 'raised',
            'expect' => 'clean',
        ],
        'libxml_set_external_entity_loader' => [
            'set' => static fn () => libxml_set_external_entity_loader(static fn () => null),
            'get' => static fn () => matrix_probe_describe(libxml_get_external_entity_loader()),
            'expect' => 'clean',
        ],
        'libxml_set_streams_context' => [
            'set' => static fn () => libxml_set_streams_context(stream_context_create(['http' => ['user_agent' => 'matrix-probe']])),
            'get' => static function (): string {
                $document = simplexml_load_file('matrixxml://agent');
                return $document === false ? 'unreadable' : (string) $document;
            },
            'expect' => 'clean',
            'requires' => 'simplexml',
        ],
        'stream_context_set_default' => [
            'set' => static fn () => stream_context_set_default(['http' => ['user_agent' => 'matrix-probe']]),
            'get' => static fn () => (string) (stream_context_get_options(stream_context_get_default())['http']['user_agent'] ?? ''),
            'expect' => 'clean',
        ],
        // A scheme the worker has stays its own: a request that replaces it
        // (or removes it, below) does so for itself only.
        'stream_wrapper_replace' => [
            'set' => static fn () => stream_wrapper_unregister('data') && stream_wrapper_register('data', MatrixProbeWrapper::class),
            'get' => static fn () => (string) @file_get_contents('data:text/plain,boot'),
            'expect' => 'clean',
        ],
        'stream_wrapper_unregister' => [
            'set' => static fn () => stream_wrapper_unregister('glob'),
            'get' => static fn () => in_array('glob', stream_get_wrappers(), true) ? 'glob' : 'no glob',
            'expect' => 'clean',
        ],
        // The response headers of the last outgoing HTTP request (ext/standard's
        // http wrapper), which its request shutdown drops; $http_response_header
        // is a variable of the calling scope only.
        'http_get_last_response_headers' => [
            'set' => static fn () => file_get_contents(matrix_probe_upstream()),
            'get' => static function (): string {
                $value = matrix_probe_upstream_header();
                return array_key_exists('http_response_header', $GLOBALS) ? "$value + global \$http_response_header" : $value;
            },
            'expect' => 'clean',
            'requires_function' => 'http_get_last_response_headers',
        ],
        // The same states, changed by the destructor of an error handler the
        // end of the request releases: no function call marks them.
        'http_get_last_response_headers_at_release' => [
            'set' => static function (): void {
                $upstream = matrix_probe_upstream();
                set_error_handler(new MatrixProbeReleaseAction(static fn () => file_get_contents($upstream)));
            },
            'get' => static fn () => matrix_probe_with_release_handler(matrix_probe_upstream_header()),
            'expect' => 'clean',
            'requires_function' => 'http_get_last_response_headers',
        ],
        'error_get_last_at_release' => [
            'set' => static fn () => set_error_handler(new MatrixProbeReleaseAction(
                static fn () => @trigger_error('matrix probe at release', E_USER_NOTICE),
            )),
            'get' => static fn () => matrix_probe_with_release_handler((string) (error_get_last()['message'] ?? '')),
            'expect' => 'clean',
        ],
        'bcscale' => [
            // bcmath.scale, a directive: lives with the worker (ADR 0055)
            'set' => static fn () => bcscale(bcscale() === 7 ? 3 : 7),
            'get' => static fn () => (string) bcscale(),
            'requires' => 'bcmath',
            'expect' => 'design',
        ],
        'pcntl_signal' => [
            'set' => static fn () => pcntl_signal(SIGWINCH, 'matrix_probe_signal'),
            'get' => static fn () => matrix_probe_describe(pcntl_signal_get_handler(SIGWINCH)),
            'requires' => 'pcntl',
            'expect' => 'clean',
        ],
        // libc's text domain: PHP never restores it.
        'textdomain' => [
            'set' => static fn () => textdomain(textdomain(null) === 'matrixprobe' ? 'messages' : 'matrixprobe'),
            'get' => static fn () => textdomain(null),
            'requires' => 'gettext',
            'expect' => 'process',
        ],
        'date_default_timezone_set' => [
            'set' => static fn () => date_default_timezone_set(date_default_timezone_get() === 'Asia/Tokyo' ? 'Europe/Lisbon' : 'Asia/Tokyo'),
            'get' => static fn () => date_default_timezone_get(),
            'expect' => 'clean',
        ],
        'setlocale' => [
            'set' => static fn () => setlocale(LC_CTYPE, matrix_probe_other_locale(LC_CTYPE) ?? 'C'),
            'get' => static fn () => (string) setlocale(LC_ALL, '0'),
            'expect' => 'clean',
        ],
        'mb_internal_encoding' => [
            'set' => static fn () => mb_internal_encoding(mb_internal_encoding() === 'ISO-8859-1' ? 'UTF-8' : 'ISO-8859-1'),
            'get' => static fn () => mb_internal_encoding(),
            'expect' => 'clean',
        ],
        'mb_detect_order' => [
            'set' => static fn () => mb_detect_order(['ISO-8859-1', 'UTF-8']),
            'get' => static fn () => implode(',', mb_detect_order()),
            'expect' => 'clean',
        ],
        'mb_regex_encoding' => [
            'set' => static fn () => mb_regex_encoding(mb_regex_encoding() === 'EUC-JP' ? 'UTF-8' : 'EUC-JP'),
            'get' => static fn () => (string) mb_regex_encoding(),
            'expect' => 'clean',
            'requires_function' => 'mb_regex_encoding',
        ],
        // PHP does not reset the default mbregex options between requests.
        'mb_regex_set_options' => [
            'set' => static fn () => mb_regex_set_options('ix'),
            'get' => static fn () => mb_regex_set_options(),
            'expect' => 'process',
            'requires_function' => 'mb_regex_set_options',
        ],
        'mb_substitute_character' => [
            'set' => static fn () => mb_substitute_character('none'),
            'get' => static fn () => (string) mb_substitute_character(),
            'expect' => 'clean',
        ],
        'mb_http_output' => [
            'set' => static fn () => mb_http_output(mb_http_output() === 'ISO-8859-1' ? 'UTF-8' : 'ISO-8859-1'),
            'get' => static fn () => (string) mb_http_output(),
            'expect' => 'clean',
        ],
        'ob_start' => [
            'set' => static fn () => ob_start(),
            'get' => static fn () => (string) ob_get_level(),
            'expect' => 'clean',
        ],
        'header_register_callback' => [
            'set' => static function (): void {
                $dir = matrix_probe_dir();
                $released = new MatrixProbeReleased("$dir/header_register_callback.released");
                header_register_callback(static function () use ($released): void {
                    header('X-Matrix-Callback: ' . $released::class);
                });
                touch("$dir/header_register_callback.registered");
            },
            'get' => static fn () => matrix_probe_held('header_register_callback'),
            'expect' => 'clean',
        ],
        // Runs when its request ends under php -S. A function that only runs
        // when the worker exits keeps what it captured, and every request that
        // registers one adds to the list.
        'register_shutdown_function' => [
            'set' => static function (): void {
                $dir = matrix_probe_dir();
                register_shutdown_function('touch', "$dir/register_shutdown_function.released");
                touch("$dir/register_shutdown_function.registered");
            },
            'get' => static fn () => matrix_probe_held('register_shutdown_function'),
            'expect' => 'clean',
        ],

        // HTTP state of the request itself.
        'header' => [
            'set' => static function (): void {
                header('X-Matrix-Probe: leaked');
                http_response_code(203);
            },
            'get' => static fn () => implode('|', array_filter(headers_list(), static fn (string $h): bool => stripos($h, 'x-matrix') === 0))
                . '@' . http_response_code(),
            'expect' => 'clean',
        ],
        'session_start' => [
            'set' => static fn () => session_start(['save_path' => matrix_probe_dir()]),
            'get' => static fn () => session_status() . ':' . session_id(),
            'requires' => 'session',
            'expect' => 'clean',
        ],
        'superglobals' => [
            'set' => static function (): void {
                $_GET['matrix_probe'] = $_POST['matrix_probe'] = $_COOKIE['matrix_probe'] = 'leaked';
                $_SERVER['MATRIX_PROBE'] = $_REQUEST['matrix_probe'] = 'leaked';
            },
            'get' => static fn () => implode(',', array_keys(array_filter([
                '_GET' => isset($_GET['matrix_probe']),
                '_POST' => isset($_POST['matrix_probe']),
                '_COOKIE' => isset($_COOKIE['matrix_probe']),
                '_SERVER' => isset($_SERVER['MATRIX_PROBE']),
                '_REQUEST' => isset($_REQUEST['matrix_probe']),
            ]))),
            'expect' => 'clean',
        ],

        // FrankenPHP's worker mode documents that it does not reset $_ENV.
        'env_superglobal' => [
            'set' => static function (): void {
                $_ENV['MATRIX_PROBE'] = 'leaked';
            },
            'get' => static fn () => (string) ($_ENV['MATRIX_PROBE'] ?? ''),
            'expect' => 'clean',
        ],

        // Live with the worker by design (FrankenPHP worker mode, Octane).
        'globals' => [
            'set' => static function (): void {
                $GLOBALS['matrix_probe_global'] = 'leaked';
            },
            'get' => static fn () => (string) ($GLOBALS['matrix_probe_global'] ?? ''),
            'expect' => 'design',
        ],
        'static_property' => [
            'set' => static function (): void {
                MatrixProbeStatic::$value = 'leaked';
            },
            'get' => static fn () => MatrixProbeStatic::$value,
            'expect' => 'design',
        ],
        'define' => [
            'set' => static fn () => define('MATRIX_PROBE_CONSTANT', 'leaked'),
            'get' => static fn () => defined('MATRIX_PROBE_CONSTANT') ? 'defined' : 'undefined',
            'expect' => 'design',
        ],
        'spl_autoload_register' => [
            'set' => static fn () => spl_autoload_register('matrix_probe_autoload'),
            'get' => static fn () => in_array('matrix_probe_autoload', spl_autoload_functions(), true) ? 'registered' : 'none',
            'expect' => 'design',
        ],
        // A new scheme or filter name stays, as libraries register theirs
        // once per process behind a static flag (#1242).
        'stream_wrapper_register' => [
            'set' => static fn () => stream_wrapper_register('matrixprobe', MatrixProbeWrapper::class),
            'get' => static fn () => in_array('matrixprobe', stream_get_wrappers(), true) ? 'registered' : 'none',
            'expect' => 'design',
        ],
        'stream_filter_register' => [
            'set' => static fn () => stream_filter_register('matrixprobe.*', MatrixProbeFilter::class),
            'get' => static fn () => in_array('matrixprobe.*', stream_get_filters(), true) ? 'registered' : 'none',
            'expect' => 'design',
        ],
    ];
}

/** Answers GET /probes, /get/<name> and /set/<name>: [status, JSON body]. */
function matrix_dispatch(string $path): array
{
    $probes = matrix_probes();
    if ($path === '/probes') {
        // A build without the probe's extension (a local C build has no pcntl) or
        // function skips it.
        return [200, json_encode(array_map(
            static fn (array $probe): string => match (true) {
                !extension_loaded($probe['requires'] ?? 'standard') => 'skip: no ' . $probe['requires'],
                // mbstring without Oniguruma (the macOS build) has no mb_regex_*()
                !function_exists($probe['requires_function'] ?? 'strlen') => 'skip: no ' . $probe['requires_function'] . '()',
                default => $probe['expect'],
            },
            $probes,
        ))];
    }
    if (preg_match('#^/(get|set)/([a-z_]+)$#', $path, $match) !== 1 || !isset($probes[$match[2]])) {
        return [404, json_encode(['error' => 'not found'])];
    }
    $probe = $probes[$match[2]];
    if ($match[1] === 'set') {
        ($probe['set'])();
    }
    return [200, json_encode(['value' => ($probe['get'])()], JSON_UNESCAPED_SLASHES)];
}
