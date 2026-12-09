<?php

declare(strict_types=1);

// php-http/psr7-integration-tests, the conformance suite of nyholm/psr7,
// slim/psr7 and laminas-diactoros, reads the factories under test from
// these constants.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

define('URI_FACTORY', Pam\Http\Psr7\Factory::class);
define('STREAM_FACTORY', Pam\Http\Psr7\Factory::class);
define('UPLOADED_FILE_FACTORY', Pam\Http\Psr7\Factory::class);
