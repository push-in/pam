<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Observe\Observe;

/** `pam inspect [script] [args...]`. */
final class Inspect extends Observe
{
    public static function names(): array
    {
        return ['inspect'];
    }

    protected function report(): string
    {
        return 'runtimeInfo';
    }
}
