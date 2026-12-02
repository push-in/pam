<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

Server::create(static fn (Request $request, Response $response): mixed => $response->send('managed'))
    ->listen((int) getenv('PAM_PORT'), '127.0.0.1');
