<?php

declare(strict_types=1);

namespace Nimbus\Mcp;

use Nimbus\App;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

/**
 * Discovered from composer.json (`extra.pam.providers`): registers the `mcp:stdio` console
 * command when symfony/console is installed. The HTTP endpoint is opt-in, with
 * `McpServer::mount()`, so installing the package exposes nothing.
 */
final class McpServiceProvider implements ServiceProviderInterface
{
    public function register(ApplicationInterface $application): void
    {
        if ($application instanceof App && class_exists(SymfonyCommand::class)) {
            $application->commands([Console\StdioCommand::class]);
        }
    }

    public function boot(ApplicationInterface $application): void
    {
    }
}
