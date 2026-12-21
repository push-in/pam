<?php

declare(strict_types=1);

// `pam start --workers 2 server.php -- foo`: the script comes after an option.
$arguments = implode(' ', array_slice($argv, 1));

\Pam\Http\Server::create(
    static fn (\Pam\Http\Request $request, \Pam\Http\Response $response): \Pam\Http\Response => $response->send("server.php {$arguments}"),
)->listen((int) (getenv('PAM_PORT') ?: 3000));
