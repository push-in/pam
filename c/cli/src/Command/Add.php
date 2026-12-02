<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

/** `pam add`. */
final class Add extends \Pam\Cli\Ecosystem\AddRemove
{
    public static function names(): array
    {
        return ['add'];
    }

    protected function adding(): bool
    {
        return true;
    }
}
