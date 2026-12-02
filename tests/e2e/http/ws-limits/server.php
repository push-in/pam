<?php

declare(strict_types=1);

$options = ['websocketMaxMessageBytes' => 4096, 'websocketQueueCapacity' => 4, 'websocketMaxConnections' => 3, 'websocketCompression' => false];
require getenv('PAM_E2E_LIB') . '/ws-server.php';
