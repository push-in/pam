<?php
// PHP 8.6 starts a Fiber with error_reporting's INI value, 0 when no php.ini
// sets it (8.5 fell back to E_ALL): PAM sets E_ALL as the default (board #54).
echo error_reporting() === E_ALL ? "main E_ALL" : "main " . error_reporting(), "\n";
$fiber = new Fiber(static function (): void {
    echo error_reporting() === E_ALL ? "fiber E_ALL" : "fiber " . error_reporting(), "\n";
});
$fiber->start();
echo (int) ini_get('error_reporting') === E_ALL ? "ini E_ALL" : "ini " . var_export(ini_get('error_reporting'), true), "\n";
