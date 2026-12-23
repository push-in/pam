<?php

declare(strict_types=1);

// Present on purpose: the script named after the options must be served, not this default.
\Pam\Http\Server::create(
    static fn (\Pam\Http\Request $request, \Pam\Http\Response $response): \Pam\Http\Response => $response->send('index.php'),
)->listen((int) (getenv('PAM_PORT') ?: 3000));
