<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Observe\Observe;

/** `pam trace [script] [args...]`. */
final class Trace extends Observe
{
    public static function names(): array
    {
        return ['trace'];
    }

    protected function report(): string
    {
        return 'runtimeDiagnostics';
    }

    protected function flag(): ?string
    {
        return 'PAM_TRACE';
    }
}
