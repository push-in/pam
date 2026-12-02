<?php

declare(strict_types=1);

namespace Nimbus\Rector\Set;

/** Rector sets of pushinbr/nimbus-rector, for `RectorConfig::configure()->withSets([...])`. */
final class NimbusSetList
{
    /** Laravel application code to Nimbus: class renames, Request calls, response(), Route facade, abort(). */
    public const LARAVEL_TO_NIMBUS = __DIR__ . '/../../config/sets/laravel-to-nimbus.php';

    /** Nimbus 0.7 to 0.8: `$app->openApi()`, `$app->docs()`, `protectTenant()` and `fakeBroadcasts()` to their packages. */
    public const NIMBUS_08 = __DIR__ . '/../../config/sets/nimbus-08.php';

    private function __construct()
    {
    }
}
