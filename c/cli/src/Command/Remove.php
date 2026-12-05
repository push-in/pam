<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

/** `pam remove`. */
final class Remove extends \Pam\Cli\Ecosystem\AddRemove
{
    public static function names(): array
    {
        return ['remove'];
    }

    protected function adding(): bool
    {
        return false;
    }
}
