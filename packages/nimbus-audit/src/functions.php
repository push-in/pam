<?php

declare(strict_types=1);

namespace Nimbus\Audit;

if (!function_exists('Nimbus\\Audit\\activity')) {
    /** A manual entry of the default `AuditLog`: `activity('billing')->performedOn($invoice)->log('Sent')`. */
    function activity(string $logName = 'default'): PendingActivity
    {
        return AuditLog::default()->activity($logName);
    }
}
