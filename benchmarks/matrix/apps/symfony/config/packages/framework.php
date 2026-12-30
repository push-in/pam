<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// symfony/skeleton's framework.yaml, plus the session in a directory of the app,
// so every server keeps its sessions in the same place whatever its php.ini says.
return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'secret' => 'pam-benchmark-matrix',
        'http_method_override' => false,
        'handle_all_throwables' => true,
        'session' => [
            'handler_id' => 'session.handler.native_file',
            'save_path' => '%kernel.project_dir%/var/sessions',
            'cookie_secure' => 'auto',
            'cookie_samesite' => 'lax',
        ],
        'php_errors' => ['log' => true],
    ]);
    $container->extension('twig', [
        'default_path' => '%kernel.project_dir%/templates',
        'strict_variables' => false,
    ]);
};
