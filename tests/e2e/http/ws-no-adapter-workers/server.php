<?php

declare(strict_types=1);

/*
 * Three workers serve WebSockets without an adapter: an event reaches only
 * the sockets of the worker that emits it. The server warns once, with the
 * line that registers an adapter (board #991).
 */
require getenv('PAM_E2E_LIB') . '/ws-http-emit.php';
