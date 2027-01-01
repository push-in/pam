<?php

declare(strict_types=1);

namespace Pam\Internal {
    /**
     * The runtime modules that only declare classes are compiled on first
     * use instead of at every boot. The server's OPcache starts empty, so the
     * prelude was compiled again on each start and reload, whether or not the
     * application used Redis, tasks, WebSocket adapters or Laravel.
     *
     * Registered first among the autoloaders, so these names resolve to the
     * runtime as they did when the modules were declared at boot.
     */
    final class LazyRuntime
    {
        /** Lower-case class name => runtime module that declares it. */
        private const MODULES = [
            'pam\\database\\isolatedpdopool' => 'database.php',
            'pam\\database\\pdoresult' => 'database.php',
            'pam\\http\\client' => 'http_client.php',
            'pam\\http\\clientresponse' => 'http_client.php',
            'pam\\laravel\\application' => 'laravel.php',
            'pam\\laravel\\requestfactory' => 'laravel.php',
            'pam\\laravel\\responsefactory' => 'laravel.php',
            'pam\\laravel\\sandbox' => 'laravel.php',
            'pam\\redis\\client' => 'redis.php',
            'pam\\redis\\redisexception' => 'redis.php',
            'pam\\task\\processexitkind' => 'tasks.php',
            'pam\\task\\processpool' => 'tasks.php',
            'pam\\task\\processresult' => 'tasks.php',
            'pam\\ws\\adapter' => 'ws.php',
            'pam\\ws\\inmemoryadapter' => 'ws.php',
            'pam\\ws\\natsadapter' => 'ws.php',
            'pam\\ws\\redisstreamsadapter' => 'ws.php',
        ];

        public static function load(string $class): void
        {
            $module = self::MODULES[\strtolower(\ltrim($class, '\\'))] ?? null;
            if ($module === null) {
                return;
            }
            $path = __DIR__ . '/' . $module;
            require $path;
            \pam_native_forget_included_file($path);
        }
    }

    \spl_autoload_register(LazyRuntime::load(...), true, true);
}
