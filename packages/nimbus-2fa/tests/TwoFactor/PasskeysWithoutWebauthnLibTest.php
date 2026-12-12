<?php

declare(strict_types=1);

namespace Nimbus\Tests\TwoFactor;

use Nimbus\TwoFactor\Passkeys;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webauthn\AuthenticatorSelectionCriteria;

/**
 * web-auth/webauthn-lib is only suggested: without it, building Passkeys says what to install
 * instead of failing on a class of the library (#631).
 */
#[CoversClass(Passkeys::class)]
final class PasskeysWithoutWebauthnLibTest extends TestCase
{
    private const string HINT = 'LogicException: Passkeys require web-auth/webauthn-lib: composer require web-auth/webauthn-lib.';

    public function testWithoutTheLibraryEveryWayToBuildPasskeysThrowsTheInstallHint(): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/passkeys-without-webauthn.php', dirname(__DIR__, 2) . '/vendor/autoload.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), $errors);
        self::assertSame(
            [
                'constructor: ' . self::HINT,
                'constructor restore: ' . self::HINT,
                'forRestoreKeys: ' . self::HINT,
            ],
            explode("\n", rtrim($output, "\n")),
            $errors,
        );
    }

    public function testTheSpelledOutUserVerificationValuesAreTheLibrarysOwn(): void
    {
        $passkeys = new \ReflectionClass(Passkeys::class);

        self::assertSame(
            AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            $passkeys->getConstant('USER_VERIFICATION_PREFERRED'),
        );
        self::assertSame(
            AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_DISCOURAGED,
            $passkeys->getConstant('USER_VERIFICATION_DISCOURAGED'),
        );
    }
}
