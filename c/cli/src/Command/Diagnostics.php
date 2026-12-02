<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Observe\Observe;

/** `pam diagnostics [script] [args...]`. */
final class Diagnostics extends Observe
{
    public static function names(): array
    {
        return ['diagnostics'];
    }

    protected function report(): string
    {
        return 'runtimeDiagnostics';
    }

    protected function flag(): ?string
    {
        return 'PAM_DIAGNOSTICS';
    }
}
