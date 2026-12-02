<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Observe\Observe;

/** `pam heap [script] [args...]`. */
final class Heap extends Observe
{
    public static function names(): array
    {
        return ['heap'];
    }

    protected function report(): string
    {
        return 'runtimeDiagnostics';
    }

    protected function section(): ?string
    {
        return 'memory';
    }

    protected function flag(): ?string
    {
        return 'PAM_DIAGNOSTICS';
    }
}
