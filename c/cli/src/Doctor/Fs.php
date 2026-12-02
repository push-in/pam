<?php

declare(strict_types=1);

namespace Pam\Cli\Doctor;

/** Filesystem error text in Rust io::Error form. */
final class Fs
{
    /** Reason a stat/lstat of $path failed, as `<reason> (os error N)`. */
    public static function statError(string $path): string
    {
        $parent = dirname($path);
        if ($parent !== $path && file_exists($parent) && !is_dir($parent)) {
            return 'Not a directory (os error 20)';
        }
        if ($parent !== $path && is_dir($parent) && !is_executable($parent)) {
            return 'Permission denied (os error 13)';
        }
        return 'No such file or directory (os error 2)';
    }
}
