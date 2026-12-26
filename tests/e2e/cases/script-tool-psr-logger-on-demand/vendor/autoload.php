<?php
// A minimal Composer autoload: psr/log by PSR-4, prepended like Composer's.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Psr\\Log\\')) {
        $file = __DIR__ . '/psr/log/src/' . substr($class, 8) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
}, true, true);
