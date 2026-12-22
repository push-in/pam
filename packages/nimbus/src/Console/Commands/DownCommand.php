<?php

declare(strict_types=1);

namespace Nimbus\Console\Commands;

use Nimbus\Console\Command;
use Nimbus\Maintenance\MaintenanceMiddleware;
use Nimbus\Maintenance\MaintenanceMode;
use Nimbus\Maintenance\MaintenanceState;

/** @internal Built-in command of bin/nimbus. */
final class DownCommand extends Command
{
    protected $signature = 'down
        {--secret= : Bypass secret (16+ characters): header or a visit to /<secret>}
        {--retry= : Retry-After in seconds}
        {--allow=* : Extra path served during maintenance (repeatable, "*" suffix for a prefix)}
        {--status=503 : Status code of the maintenance answer}
        {--message= : Short message for the answer}';

    protected $description = 'Puts the application in maintenance mode.';

    public function __construct(private readonly string $root)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $secret = $this->stringOption('secret');
        if ($secret !== null && (strlen($secret) < 16 || strlen($secret) > 255 || preg_match('#^[A-Za-z0-9._~-]+$#D', $secret) !== 1)) {
            $this->error('The secret needs 16 to 255 URL-safe characters (letters, digits, ".", "_", "~", "-").');
            return self::INVALID;
        }
        $retry = $this->stringOption('retry');
        $status = $this->stringOption('status') ?? '503';
        if (($retry !== null && !ctype_digit($retry)) || !ctype_digit($status)) {
            $this->error('--retry and --status take whole numbers.');
            return self::INVALID;
        }
        $allow = $this->option('allow');
        try {
            $state = new MaintenanceState(
                time(),
                (int) $status,
                $retry === null ? null : (int) $retry,
                is_array($allow) ? array_values(array_filter($allow, is_string(...))) : [],
                $this->stringOption('message'),
                $secret === null ? null : MaintenanceState::hashSecret($secret),
            );
        } catch (\InvalidArgumentException $invalid) {
            $this->error($invalid->getMessage());
            return self::INVALID;
        }
        $mode = MaintenanceMode::fromEnvironment($this->root);
        $mode->down($state);
        $this->info("Application is in maintenance mode ({$mode->file()}).");
        if ($secret !== null) {
            $this->line('Bypass: visit /<secret> or send the ' . MaintenanceMiddleware::BYPASS_HEADER . ' header.');
        }
        return self::SUCCESS;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);
        return is_string($value) && $value !== '' ? $value : null;
    }
}
