<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

// websocketResumeSecret shorter than 32 bytes is a configuration error (PAM-E008).
Server::create(static fn (Request $request, Response $response) => $response->send('ok'))
    ->listen(39999, options: ['websocketResumeSecret' => 'too-short']);
