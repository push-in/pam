<?php

declare(strict_types=1);

$options = ['websocketOrigins' => ['https://app.example']];
require getenv('PAM_E2E_LIB') . '/ws-server.php';
