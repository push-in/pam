<?php

declare(strict_types=1);

// Outside a request File::read()/write() take the blocking fallback. It must
// fail like the native operation (board #944): a RuntimeException, never an
// empty string for a directory, and no notice or warning on the way.
use Pam\Filesystem\File;

$reported = [];
set_error_handler(static function (int $type, string $message) use (&$reported): bool {
    $reported[] = $message;
    return true;
});
$directory = sys_get_temp_dir() . '/pam-e2e-file-fallback-' . getmypid();
mkdir($directory);
$cases = [
    'read-directory' => static fn () => File::read($directory),
    'read-missing' => static fn () => File::read('/nonexistent-pam-e2e/file.txt'),
    'write-missing' => static fn () => File::write('/nonexistent-pam-e2e/file.txt', 'x', atomic: false),
    'write-directory' => static fn () => File::write($directory, 'x', atomic: false),
    'round-trip' => static fn () => File::write($directory . '/data.txt', 'hello') . ' ' . File::read($directory . '/data.txt'),
];
foreach ($cases as $name => $case) {
    try {
        $result = ['returned' => $case()];
    } catch (\Throwable $error) {
        $result = ['class' => $error::class, 'message' => str_replace($directory, '<DIR>', $error->getMessage())];
    }
    echo $name, ' ', json_encode($result, JSON_UNESCAPED_SLASHES), "\n";
}
@unlink($directory . '/data.txt');
rmdir($directory);
echo 'reported ', json_encode($reported, JSON_UNESCAPED_SLASHES), "\n";
