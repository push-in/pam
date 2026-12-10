<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

/** The outcome of checking a TOTP or recovery code with `TwoFactor::check()` or `checkRecoveryCode()`. */
enum CodeCheck
{
    /** The code was right; it is spent and the subject's failure count and lock are cleared. */
    case Accepted;

    /** The code was checked and is wrong (or the subject has no confirmed TOTP); the attempt counts. */
    case Rejected;

    /**
     * The code was not checked: wrong codes locked the subject, possibly a concurrent request
     * between the caller's `lockedUntil()` check and this one. Answer like a lock seen up front.
     */
    case Locked;
}
