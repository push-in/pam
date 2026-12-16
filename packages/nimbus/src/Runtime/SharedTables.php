<?php

declare(strict_types=1);

namespace Nimbus\Runtime;

use Pam\Shared\Table;

/**
 * Whether Nimbus keeps process-wide state (metrics, rate-limit buckets) in a named PAM
 * shared table, so every worker of a cluster sees the same values.
 *
 * @internal Implementation detail of Nimbus, excluded from the semver promise; use the public API that wraps it.
 */
final class SharedTables
{
    private static ?bool $assumed = null;

    /** Whether the running PAM runtime offers named shared tables (`Pam\Shared\Table`). */
    public static function available(): bool
    {
        return self::$assumed ?? (class_exists(Table::class) && Table::available());
    }

    /**
     * Answers available() with $available until called again with null, which asks the
     * runtime again. Nimbus's own suite uses it to cover both paths on any PHP.
     */
    public static function assume(?bool $available): void
    {
        self::$assumed = $available;
    }
}
