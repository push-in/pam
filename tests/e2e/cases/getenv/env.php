<?php
var_export(getenv('E2E_GREETING'));
echo "\n";
var_export(getenv('E2E_EMPTY'));
echo "\n";
var_export(getenv('E2E_DEFINITELY_UNSET'));
echo "\n";
var_export($_ENV['E2E_GREETING'] ?? 'not in $_ENV');
echo "\n";
