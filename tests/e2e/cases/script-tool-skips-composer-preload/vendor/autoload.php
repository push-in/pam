<?php
// Composer's autoload "files": each identifier is required once per process.
// The first one is react/promise's functions_include.php identifier.
foreach ([
    'ad155f8f1cf0d418fe49e248db8c661b' => __DIR__ . '/acme/promise/functions.php',
    '265b4faa2b3a9766332744949e83bf97' => __DIR__ . '/acme/framework/helpers.php',
] as $fileIdentifier => $file) {
    if (empty($GLOBALS['__composer_autoload_files'][$fileIdentifier])) {
        $GLOBALS['__composer_autoload_files'][$fileIdentifier] = true;
        require $file;
    }
}
