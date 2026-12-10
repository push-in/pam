<?php

declare(strict_types=1);

namespace Pam\Cli;

/**
 * A CLI failure. The kind is the `pamc_error_kind` of c/src/pamc.h, so the
 * envelope (text or --json-errors) matches `pamc_fail` byte for byte.
 */
final class Fail extends \RuntimeException
{
    public const SCRIPT_UNAVAILABLE = 1;
    public const NOT_A_FILE = 2;
    public const DEVELOPMENT = 3;
    public const CLUSTER = 4;
    public const COMMAND = 5;
    public const DOCTOR = 6;
    public const RUNTIME = 7;
    public const SERVER = 8;
    public const NETWORK = 9;

    private const REMEDIATION = [
        self::SCRIPT_UNAVAILABLE => 'check that the path exists and points to the intended file',
        self::NOT_A_FILE => 'check that the path exists and points to the intended file',
        self::DEVELOPMENT => 'fix the reported development error, then restart `pam dev`',
        self::CLUSTER => 'run `pam doctor`, inspect worker logs, then retry the command',
        self::COMMAND => 'run `pam --help` or `pam help <command>` for valid usage',
        self::DOCTOR => 'run `pam doctor --fix`, then repeat `pam doctor`',
        self::RUNTIME => 'run `pam doctor` and inspect the PHP runtime diagnostics',
        self::SERVER => 'inspect the server configuration and retry after `pam doctor`',
        self::NETWORK => 'check the network connection and proxy settings, then retry',
    ];

    /** @param ?string $fix Remediation for this failure in place of the kind's generic one. */
    public function __construct(
        string $message,
        public readonly int $kind = self::COMMAND,
        ?\Throwable $previous = null,
        private readonly ?string $fix = null,
    ) {
        parent::__construct($message, $kind, $previous);
    }

    /** `cannot open <path>: No such file or directory (os error 2)`, as Rust io::Error printed it. */
    public static function cannotOpen(string $path, int $errno = 2): self
    {
        $reason = function_exists('posix_strerror') ? posix_strerror($errno) : 'No such file or directory';
        return new self("cannot open {$path}: {$reason} (os error {$errno})", self::SCRIPT_UNAVAILABLE);
    }

    public function exitCode(): int
    {
        return $this->kind === self::SCRIPT_UNAVAILABLE || $this->kind === self::NOT_A_FILE ? 66 : 70;
    }

    public function remediation(): string
    {
        return $this->fix ?? self::REMEDIATION[$this->kind] ?? self::REMEDIATION[self::COMMAND];
    }

    public function verificationCommand(): string
    {
        return match ($this->kind) {
            self::SCRIPT_UNAVAILABLE, self::NOT_A_FILE => 'pam doctor',
            self::COMMAND => 'pam --help',
            default => 'pam doctor --json',
        };
    }

    /** Prints the envelope and returns the process exit code. */
    public function report(Io $io): int
    {
        if ($io->jsonErrors()) {
            $io->out(Json::pretty([
                'errorCode' => $this->kind,
                'exitCode' => $this->exitCode(),
                'message' => $this->getMessage(),
                'remediation' => $this->remediation(),
                'schema' => 1,
                'verificationCommand' => $this->verificationCommand(),
            ]) . "\n");
            return $this->exitCode();
        }
        $io->err(sprintf(
            "%s %s %s\n%s\n%s\n",
            $io->danger('× ERROR', true),
            $io->muted(sprintf('[PAM-E%03d]', $this->kind), true),
            $this->getMessage(),
            $io->muted('  Fix: ' . $this->remediation(), true),
            $io->muted('  Verify: ' . $this->verificationCommand(), true),
        ));
        return $this->exitCode();
    }
}
