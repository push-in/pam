<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// The runner starts this once; check.sh starts two of it at the same
// instant on another port, each saying which one it is in every answer.
$instance = getenv('PAM_E2E_INSTANCE') ?: 'first';

Server::create(static fn (Request $request, Response $response): Response => $response->send($instance))
    ->listen((int) getenv('PAM_PORT'), '127.0.0.1');
