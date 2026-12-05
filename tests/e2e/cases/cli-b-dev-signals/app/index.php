<?php
use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

file_put_contents(__DIR__ . '/../runtime.pid', getmypid() . "\n");
Server::create(static fn (Request $request, Response $response) => $response->send('ok'))
    ->listen((int) getenv('PAM_TEST_PORT'));
