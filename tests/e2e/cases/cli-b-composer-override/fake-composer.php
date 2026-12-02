<?php
echo 'arguments=', json_encode(array_slice($argv, 1)), "\n";
echo 'composer-mode=', getenv('PAM_COMPOSER_MODE') ?: '-', "\n";
echo 'sapi=', PHP_SAPI, "\n";
exit(2);
