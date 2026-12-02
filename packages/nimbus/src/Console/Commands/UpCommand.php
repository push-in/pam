<?php

declare(strict_types=1);

namespace Nimbus\Console\Commands;

use Nimbus\Console\Command;
use Nimbus\Maintenance\MaintenanceMode;

/** @internal Built-in command of bin/nimbus. */
final class UpCommand extends Command
{
    protected $signature = 'up';

    protected $description = 'Brings the application out of maintenance mode.';

    public function __construct(private readonly string $root)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info(MaintenanceMode::fromEnvironment($this->root)->up()
            ? 'Application is live.'
            : 'Application was not in maintenance mode.');
        return self::SUCCESS;
    }
}
