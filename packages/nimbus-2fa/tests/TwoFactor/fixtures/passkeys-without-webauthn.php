<?php

declare(strict_types=1);

// Builds Passkeys in a process whose autoloader cannot find web-auth/webauthn-lib, as in an
// application that did not install the suggested package. Prints one line per case:
// "<case>: <exception class>: <message>". Argument: the Composer autoload.php to use.

use Nimbus\TwoFactor\Passkeys;
use Nimbus\TwoFactor\TwoFactorStore;

$loader = require $argv[1];
spl_autoload_unregister([$loader, 'loadClass']);
spl_autoload_register(static function (string $class) use ($loader): void {
    if (!str_starts_with($class, 'Webauthn\\')) {
        $loader->loadClass($class);
    }
});
if (class_exists(Webauthn\PublicKeyCredentialCreationOptions::class)) {
    fwrite(STDERR, "web-auth/webauthn-lib is still loadable\n");
    exit(2);
}

// The store is never reached before the library check.
$store = (new ReflectionClass(TwoFactorStore::class))->newInstanceWithoutConstructor();
$cases = [
    'constructor' => static fn (): Passkeys => new Passkeys($store, 'Acme', 'example.test', ['https://example.test']),
    'constructor restore' => static fn (): Passkeys => new Passkeys(
        $store,
        'Acme',
        'example.test',
        ['android:apk-key-hash:x'],
        kind: Passkeys::KIND_RESTORE,
    ),
    'forRestoreKeys' => static fn (): Passkeys => Passkeys::forRestoreKeys($store, 'Acme', 'example.test', ['android:apk-key-hash:x']),
];
foreach ($cases as $name => $case) {
    try {
        $case();
        echo "{$name}: no exception\n";
    } catch (Throwable $e) {
        echo $name, ': ', $e::class, ': ', $e->getMessage(), "\n";
    }
}
