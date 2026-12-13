<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// The runner starts this as the first pam on the port; check.sh starts it
// again on the same port as a second pam, which says so in every answer.
$instance = getenv('PAM_E2E_INSTANCE') ?: 'first';

Server::create(static fn (Request $request, Response $response): Response => $response->send($instance))
    ->listen((int) getenv('PAM_PORT'), '127.0.0.1');
