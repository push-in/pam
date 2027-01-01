<?php

declare(strict_types=1);

// maxRequests: 3 starts the worker's PHP request again every 3 requests. /set
// changes states PAM undoes after each request (environment, working
// directory, error handler) and states that stay in the worker by design (an
// INI directive, a stream wrapper, a global, a static); a restart drops all of
// them, and the entrypoint runs again.
final class E2eRestartWrapper
{
    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return false;
    }
}

$generation = bin2hex(random_bytes(4));
$bootCwd = getcwd();

pam_handle_requests(static function () use ($generation, $bootCwd): void {
    static $served = 0;
    $served++;
    if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/set') {
        ini_set('precision', '5');
        putenv('PAM_E2E_RESTART=set');
        chdir('/');
        set_error_handler(static fn (): bool => true);
        stream_wrapper_register('e2erestart', E2eRestartWrapper::class);
        $GLOBALS['e2e_restart'] = 'set';
        echo 'set';
        return;
    }
    $handler = set_error_handler(null);
    restore_error_handler();
    echo implode(' ', [
        $generation,
        $served,
        'pid=' . getmypid(),
        'precision=' . ini_get('precision'),
        'env=' . var_export(getenv('PAM_E2E_RESTART'), true),
        'cwd=' . (getcwd() === $bootCwd ? 'boot' : getcwd()),
        'handler=' . ($handler === null ? 'none' : 'set'),
        'wrapper=' . (in_array('e2erestart', stream_get_wrappers(), true) ? 'set' : 'none'),
        'global=' . ($GLOBALS['e2e_restart'] ?? 'none'),
    ]);
}, ['maxRequests' => 3]);
