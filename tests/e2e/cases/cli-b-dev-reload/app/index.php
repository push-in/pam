<?php
require __DIR__ . '/lib.php';
file_put_contents(__DIR__ . '/../boots.log', 'boot child=' . getenv('PAM_DEV_CHILD') . ' version=' . LIB_VERSION . "\n", FILE_APPEND);
while (true) {
    sleep(1);
}
