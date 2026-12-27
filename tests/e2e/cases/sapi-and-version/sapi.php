<?php
echo php_sapi_name(), "\n";
echo PHP_SAPI, "\n";
// The series itself is pinned by runtime/catalog.json and its policy test;
// this case also runs against the next series (PHP 8.6 preview job, board #54).
$series = PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;
echo $series === implode(".", array_slice(explode(".", PHP_VERSION), 0, 2)) ? "series consistent" : "series mismatch", "\n";
echo PHP_VERSION_ID >= 80500 ? "8.5 or newer" : "older than 8.5", "\n";
echo PHP_OS_FAMILY, "\n";
