<?php

declare(strict_types=1);

$options = ['websocketResumeSecret' => 'e2e-resume-secret-0123456789abcdef', 'websocketResumeTtlSeconds' => 600];
require getenv('PAM_E2E_LIB') . '/ws-server.php';
