<?php
// The pam_native_* bridge stays callable while PHP shuts down: from shutdown
// functions and from destructors (a request Fiber left suspended unwinds
// through the runtime's cleanup there). It was unregistered first.
// A Reflection object of a bridge function, alive until shutdown, crashed the
// engine too ("zend_mm_heap corrupted"), and so did the output functions of
// A native function called from a destructor.
$reflected = new ReflectionFunction('pam_native_abi_version');
$probe = new class {
    public function __destruct()
    {
        echo 'destructor: SID ', var_export(pam_native_set_sid(''), true), PHP_EOL;
        ob_start();
        echo 'parked';
        $parked = pam_native_output_park('destructor', 0);
        $unparked = pam_native_output_unpark('destructor');
        $body = ob_get_clean();
        pam_native_output_drop('destructor');
        echo 'destructor: park ', $parked, ', unpark ', $unparked, ', body ', $body, PHP_EOL;
        // The header callback ones.
        $ran = false;
        header_register_callback(static function () use (&$ran): void {
            $ran = true;
        });
        $callbackParked = pam_native_header_callback_park('destructor');
        pam_native_header_callback_unpark('destructor');
        $sent = pam_native_send_header_callback();
        echo 'destructor: header callback parked ', var_export($callbackParked, true),
            ', sent ', var_export($sent, true), ', ran ', var_export($ran, true), PHP_EOL;
        // And the stream header one.
        pam_native_mark_headers_sent();
        echo 'destructor: headers sent ', var_export(headers_sent(), true), PHP_EOL;
    }
};
register_shutdown_function(static function (): void {
    echo 'shutdown function: ABI ', pam_native_abi_version() > 0 ? 'set' : 'missing', PHP_EOL;
});
echo 'script done: reflected ', $reflected->getName(), PHP_EOL;
