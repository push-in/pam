<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Observe\Observe;

/** `pam fibers [script] [args...]`. */
final class Fibers extends Observe
{
    public static function names(): array
    {
        return ['fibers'];
    }

    protected function report(): string
    {
        return 'runtimeDiagnostics';
    }

    protected function section(): ?string
    {
        return 'fibers';
    }

    protected function flag(): ?string
    {
        return 'PAM_DIAGNOSTICS';
    }
}
