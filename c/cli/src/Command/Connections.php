<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Observe\Observe;

/** `pam connections [script] [args...]`. */
final class Connections extends Observe
{
    public static function names(): array
    {
        return ['connections'];
    }

    protected function report(): string
    {
        return 'runtimeDiagnostics';
    }

    protected function section(): ?string
    {
        return 'connections';
    }

    protected function flag(): ?string
    {
        return 'PAM_DIAGNOSTICS';
    }
}
