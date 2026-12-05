<?php

declare(strict_types=1);

namespace Nimbus\Audit;

/**
 * An optional base class for audited entities, for code that prefers extending a class to
 * using the `Auditable` trait; both are recorded the same way.
 */
abstract class AuditedEntity
{
    use Auditable;
}
