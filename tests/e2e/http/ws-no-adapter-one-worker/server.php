<?php

declare(strict_types=1);

/*
 * One worker serves WebSockets without an adapter: every socket is in the
 * process that emits, so there is nothing to warn about.
 */
require getenv('PAM_E2E_LIB') . '/ws-http-emit.php';
