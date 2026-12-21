<?php
// The pam_native_* bridge stays callable while PHP shuts down: from shutdown
// functions and from destructors (a request Fiber left suspended unwinds
// through the runtime's cleanup there). It was unregistered first (#977).
$probe = new class {
    public function __destruct()
    {
        echo 'destructor: SID ', var_export(pam_native_set_sid(''), true), PHP_EOL;
    }
};
register_shutdown_function(static function (): void {
    echo 'shutdown function: ABI ', pam_native_abi_version() > 0 ? 'set' : 'missing', PHP_EOL;
});
echo 'script done', PHP_EOL;
