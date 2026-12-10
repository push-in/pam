<?php

declare(strict_types=1);

namespace Nimbus\Audit;

/**
 * Marks an Arcano entity whose creation, updates and deletion `AuditObserver` records.
 * Override the methods to change what is kept:
 *
 * - `auditExclude()`: fields never recorded (besides the always excluded secrets, such as
 *   `password`, `password_hash`, `remember_token`, `two_factor_secret`);
 * - `auditMask()`: fields recorded as `***` (that they changed, not the value); fields named
 *   `password*` that hold text or a list (`passwordResetToken`, `password_history`) always are;
 * - `auditLogName()`: the log of the entries (`default`).
 */
trait Auditable
{
    /** @return list<string> */
    public function auditExclude(): array
    {
        return [];
    }

    /** @return list<string> */
    public function auditMask(): array
    {
        return [];
    }

    public function auditLogName(): string
    {
        return 'default';
    }
}
