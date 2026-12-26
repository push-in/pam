<?php

declare(strict_types=1);

/**
 * The PHP settings a live worker runs with. run.sh records them for each
 * runtime and stops if OPcache or the JIT differ.
 *
 * @return array<string, mixed>
 */
function per_request_cost_settings(): array
{
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    $flag = static fn (string $name): bool => filter_var(ini_get($name), FILTER_VALIDATE_BOOLEAN);

    return [
        'php' => PHP_VERSION,
        'sapi' => PHP_SAPI,
        'pid' => getmypid(),
        'opcache' => $status['opcache_enabled'] ?? false,
        'jit' => ini_get('opcache.jit'),
        'jit_on' => $status['jit']['on'] ?? false,
        'jit_buffer_size' => $status['jit']['buffer_size'] ?? 0,
        'validate_timestamps' => $flag('opcache.validate_timestamps'),
        'memory_limit' => ini_get('memory_limit'),
        'extensions' => count(get_loaded_extensions()),
    ];
}

/** The 10 response headers of the /headers route. */
const PER_REQUEST_COST_RESPONSE_HEADERS = [
    'Cache-Control' => 'no-store, max-age=0',
    'X-Request-Id' => '0f5c3e1a-7d42-4b8e-9a61-2c9d8e7f1b30',
    'X-Frame-Options' => 'DENY',
    'X-Content-Type-Options' => 'nosniff',
    'Referrer-Policy' => 'strict-origin-when-cross-origin',
    'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains',
    'Content-Security-Policy' => "default-src 'self'",
    'Vary' => 'Accept-Encoding, Cookie',
    'X-Runtime' => 'bench',
    'X-Trace' => 'per-request-cost',
];
