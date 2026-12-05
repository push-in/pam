<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor\Console;

use Nimbus\Console\Command;
use Nimbus\TwoFactor\TwoFactorStore;

/** @internal */
final class PruneChallengesCommand extends Command
{
    protected $signature = 'two-factor:prune';

    protected $description = 'Deletes the expired two-factor login challenges and passkey ceremonies.';

    public function handle(): int
    {
        $container = $this->app()->container();
        $store = $container->has(TwoFactorStore::class) ? $container->get(TwoFactorStore::class) : null;
        if (!$store instanceof TwoFactorStore) {
            $this->error('TwoFactorStore is not bound: register ArcanoServiceProvider (or bind Nimbus\\TwoFactor\\TwoFactorStore).');
            return self::FAILURE;
        }
        $this->info('Deleted ' . $store->pruneChallenges() . ' expired challenges.');
        return self::SUCCESS;
    }
}
