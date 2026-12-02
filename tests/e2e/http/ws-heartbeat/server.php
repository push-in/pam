<?php

declare(strict_types=1);

$options = ['websocketHeartbeatMs' => 200, 'websocketTimeoutMs' => 700];
require getenv('PAM_E2E_LIB') . '/ws-server.php';
