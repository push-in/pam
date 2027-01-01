<?php

declare(strict_types=1);

namespace Nimbus\Search;

/**
 * Entry point of searches: `Search::query(Product::class, 'shoes')->where('status', 'active')
 * ->paginate(20, $request)`. `SearchServiceProvider` sets the default manager at boot.
 */
final class Search
{
    private static ?SearchManager $default = null;

    public static function setDefault(?SearchManager $manager): void
    {
        self::$default = $manager;
    }

    /**
     * @template T of object
     * @param class-string<T> $class a #[Searchable] entity class
     * @return SearchQuery<T>
     */
    public static function query(string $class, string $text, ?SearchManager $manager = null): SearchQuery
    {
        $manager ??= self::$default ?? throw new \LogicException('No search manager: register SearchServiceProvider or pass one.');
        $index = $manager->indexOf($class) ?? throw new \InvalidArgumentException("{$class} has no #[Searchable] attribute.");

        /** @var SearchQuery<T> $query */
        $query = new SearchQuery($manager, $index, $text);

        return $query;
    }
}
