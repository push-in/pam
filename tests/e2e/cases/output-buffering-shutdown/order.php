<?php
final class Tracer
{
    public function __destruct()
    {
        echo "6 destructor\n";
    }
}

$tracer = new Tracer();
register_shutdown_function(static function (): void {
    echo "4 shutdown first\n";
});
register_shutdown_function(static function (): void {
    echo "5 shutdown second (level ", ob_get_level(), ")\n";
});

echo "1 plain\n";
ob_start(static fn (string $buffer): string => strtoupper($buffer));
echo "2 buffered and uppercased\n";
ob_end_flush();
ob_start();
echo "discarded\n";
ob_end_clean();
ob_start();
echo "3 captured";
$captured = ob_get_clean();
echo "[", $captured, "]\n";
ob_start();
echo "7 left open at exit\n";
