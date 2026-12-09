<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Observe\Observe;

/** `pam profile [script] [args...]`. */
final class Profile extends Observe
{
    public static function names(): array
    {
        return ['profile'];
    }

    protected function report(): string
    {
        return 'runtimeDiagnostics';
    }

    protected function flag(): ?string
    {
        return 'PAM_PROFILE';
    }
}
