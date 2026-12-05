<?php
echo php_sapi_name(), "\n";
echo PHP_SAPI, "\n";
echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION, "\n";
echo implode(".", array_slice(explode(".", PHP_VERSION), 0, 2)), "\n";
echo PHP_OS_FAMILY, "\n";
