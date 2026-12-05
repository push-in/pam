<?php
\Pam\Http\Server::create(fn($q, $r) => $r)->listen((int) (getenv("PAM_PORT") ?: 18450), '127.0.0.1', ['responseCachePurgePath' => '/purge', 'responseCachePurgeSecret' => 'short']);
