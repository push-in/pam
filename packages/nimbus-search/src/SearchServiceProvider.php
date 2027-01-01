<?php

declare(strict_types=1);

namespace Nimbus\Search;

use Nimbus\App;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoManager;
use Nimbus\Jobs\JobDispatcher;
use Nimbus\Search\Engines\DatabaseEngine;
use Nimbus\Search\Engines\MeilisearchEngine;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

/**
 * Discovered from composer.json (`extra.pam.providers`): registers `search:import` and
 * `search:flush` (with symfony/console) and, at boot, with Arcano, binds a
 * `SearchManager` unless the application bound its own, makes it the default of
 * `Search::query()` and registers `SearchObserver`. The engine is the container's
 * `SearchEngine`, else the driver named by `SEARCH_DRIVER` (`meilisearch` or `database`, the
 * default). With a `JobDispatcher` in the container, index updates go through the queue.
 */
final class SearchServiceProvider implements ServiceProviderInterface
{
    public function register(ApplicationInterface $application): void
    {
        if ($application instanceof App && class_exists(SymfonyCommand::class)) {
            $application->commands([Console\ImportCommand::class, Console\FlushCommand::class]);
        }
    }

    public function boot(ApplicationInterface $application): void
    {
        if (!$application instanceof App) {
            return;
        }
        $container = $application->container();
        $manager = self::manager($container);
        if ($manager === null) {
            return;
        }
        Search::setDefault($manager);
        $manager->arcano()->observe(new SearchObserver($manager));
    }

    private static function manager(Container $container): ?SearchManager
    {
        if ($container->has(SearchManager::class)) {
            $bound = $container->get(SearchManager::class);

            return $bound instanceof SearchManager ? $bound : null;
        }
        $arcano = $container->has(ArcanoManager::class) ? $container->get(ArcanoManager::class) : null;
        if (!$arcano instanceof ArcanoManager) {
            return null;
        }
        $engine = $container->has(SearchEngine::class) ? $container->get(SearchEngine::class) : self::engine($arcano);
        $jobs = $container->has(JobDispatcher::class) ? $container->get(JobDispatcher::class) : null;
        $manager = new SearchManager(
            $engine instanceof SearchEngine ? $engine : new DatabaseEngine($arcano),
            $arcano,
            $jobs instanceof JobDispatcher ? $jobs : null,
        );
        $container->instance(SearchManager::class, $manager);

        return $manager;
    }

    /**
     * `SEARCH_DRIVER=meilisearch` with `MEILISEARCH_HOST` and, unless the server runs without
     * one, `MEILISEARCH_KEY`; else (`database`, or unset) the database driver.
     */
    private static function engine(ArcanoManager $arcano): SearchEngine
    {
        $driver = getenv('SEARCH_DRIVER') ?: 'database';
        if ($driver === 'database') {
            return new DatabaseEngine($arcano);
        }
        if ($driver !== 'meilisearch') {
            throw new \LogicException("SEARCH_DRIVER={$driver} is not a search driver (meilisearch, database).");
        }
        $host = getenv('MEILISEARCH_HOST');
        if (!\is_string($host) || $host === '') {
            throw new \LogicException('SEARCH_DRIVER=meilisearch needs MEILISEARCH_HOST.');
        }
        $key = getenv('MEILISEARCH_KEY');

        return MeilisearchEngine::connect($host, \is_string($key) && $key !== '' ? $key : null);
    }
}
