<?php
// The tool's own Composer autoload: a prefixed copy of the same package,
// registered under the same "files" identifier.
foreach ([
    'ad155f8f1cf0d418fe49e248db8c661b' => __DIR__ . '/acme/promise/functions.php',
] as $fileIdentifier => $file) {
    if (empty($GLOBALS['__composer_autoload_files'][$fileIdentifier])) {
        $GLOBALS['__composer_autoload_files'][$fileIdentifier] = true;
        require $file;
    }
}
