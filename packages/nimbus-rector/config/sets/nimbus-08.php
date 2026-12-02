<?php

declare(strict_types=1);

use Nimbus\Rector\Rector\Nimbus08MovedApiRector;
use Rector\Config\RectorConfig;

/**
 * Nimbus 0.7 → 0.8: rewrites the core methods that moved to packages. Classes kept their
 * names; add the packages with `vendor/bin/nimbus-packages --write`.
 */
return static function (RectorConfig $rectorConfig): void {
    $rectorConfig->rule(Nimbus08MovedApiRector::class);
};
