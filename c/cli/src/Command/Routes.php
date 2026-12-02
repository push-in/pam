<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Observe\Observe;

/** `pam routes [script] [args...]`. */
final class Routes extends Observe
{
    public static function names(): array
    {
        return ['routes'];
    }

    protected function report(): string
    {
        return 'routesInfo';
    }
}
