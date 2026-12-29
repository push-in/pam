<?php

// A symfony/runtime front controller served by `pam start` (board #1464): the
// worker does not preload the Composer autoload, so vendor/autoload_runtime.php
// runs the application, whose runner listens in the worker, as a runtime for
// PAM does.
require_once __DIR__.'/vendor/autoload_runtime.php';

return static fn (): object => new class {
    public function run(): int
    {
        Pam\Http\Server::createNative(static function (): void {
            echo class_exists(Fixture\Loaded::class, false) ? 'served by the runtime' : 'autoloader missing';
        })->listen((int) getenv('PAM_PORT'), '127.0.0.1');

        return 0;
    }
};
