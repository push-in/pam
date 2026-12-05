<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

Server::create(static fn (Request $request, Response $response): Response => $response->send('release-b'))
    ->listen((int) (getenv('PAM_PORT') ?: 3000));
