<?php

declare(strict_types=1);

namespace Pam\Cli;

/**
 * Terminal output for tooling commands (port of src/terminal.rs).
 *
 * out()/err() write the text verbatim (no newline is added); line() and
 * errLine() append one. Color helpers paint for stdout by default; pass
 * `$stderr = true` for text written with err(). Colors follow NO_COLOR,
 * TERM=dumb and PAM_COLOR=never|always, then TTY detection.
 */
final class Io
{
    /** @var resource */
    private $stdout;
    /** @var resource */
    private $stderr;
    /** @var resource|null */
    private $stdin = null;
    private bool $stdoutTty;
    private bool $stderrTty;
    private bool $stdoutColor;
    private bool $stderrColor;

    /**
     * @param resource|null $stdout
     * @param resource|null $stderr
     */
    public function __construct(
        private readonly bool $jsonErrors = false,
        $stdout = null,
        $stderr = null,
    ) {
        $this->stdout = $stdout ?? (defined('STDOUT') ? STDOUT : fopen('php://stdout', 'wb'));
        $this->stderr = $stderr ?? (defined('STDERR') ? STDERR : fopen('php://stderr', 'wb'));
        $this->stdoutTty = self::isTty($this->stdout);
        $this->stderrTty = self::isTty($this->stderr);
        $this->stdoutColor = self::colorEnabled($this->stdoutTty);
        $this->stderrColor = self::colorEnabled($this->stderrTty);
    }

    public function out(string $text): void
    {
        fwrite($this->stdout, $text);
    }

    public function err(string $text): void
    {
        fwrite($this->stderr, $text);
    }

    public function line(string $text = ''): void
    {
        fwrite($this->stdout, $text . "\n");
    }

    public function errLine(string $text = ''): void
    {
        fwrite($this->stderr, $text . "\n");
    }

    /** True when stdout is a terminal (prompts and launchers are allowed). */
    public function interactive(): bool
    {
        return $this->stdoutTty;
    }

    /** True when stdin is a terminal. */
    public function stdinInteractive(): bool
    {
        return self::isTty($this->input());
    }

    /** Prints a prompt on stdout and reads one line (null at end of input). */
    public function ask(string $prompt): ?string
    {
        $this->out($prompt);
        $line = fgets($this->input());
        return $line === false ? null : rtrim($line, "\r\n");
    }

    public function jsonErrors(): bool
    {
        return $this->jsonErrors;
    }

    public function colors(bool $stderr = false): bool
    {
        return $stderr ? $this->stderrColor : $this->stdoutColor;
    }

    public function paint(string $text, string $code, bool $stderr = false): string
    {
        return $this->colors($stderr) ? "\033[{$code}m{$text}\033[0m" : $text;
    }

    public function brand(string $text, bool $stderr = false): string
    {
        return $this->paint($text, '1;96', $stderr);
    }

    public function heading(string $text, bool $stderr = false): string
    {
        return $this->paint($text, '1;97', $stderr);
    }

    public function accent(string $text, bool $stderr = false): string
    {
        return $this->paint($text, '96', $stderr);
    }

    public function muted(string $text, bool $stderr = false): string
    {
        return $this->paint($text, '2;37', $stderr);
    }

    public function success(string $text, bool $stderr = false): string
    {
        return $this->paint($text, '1;92', $stderr);
    }

    public function warning(string $text, bool $stderr = false): string
    {
        return $this->paint($text, '1;93', $stderr);
    }

    public function danger(string $text, bool $stderr = false): string
    {
        return $this->paint($text, '1;91', $stderr);
    }

    public function command(string $text, bool $stderr = false): string
    {
        return $this->paint($text, '1;96', $stderr);
    }

    /**
     * `! WARNING [PAM-Wnnn] message` and its fix on stderr, as the C core's
     * pamc_warn() prints them (docs/cli.md lists the codes); the command goes on.
     */
    public function warn(int $code, string $message, string $fix): void
    {
        $this->errLine($this->warning('! WARNING', true) . ' ' . $this->muted(sprintf('[PAM-W%03d]', $code), true) . " {$message}");
        $this->errLine($this->muted("  Fix: {$fix}", true));
    }

    /** `● [ok] message` style status line (state: ok, warn, fail, info). */
    public function status(string $state, string $message, bool $stderr = false): string
    {
        [$marker, $label] = match ($state) {
            'ok' => [$this->success('●', $stderr), $this->success('[ok]', $stderr)],
            'warn' => [$this->warning('▲', $stderr), $this->warning('[warn]', $stderr)],
            'fail' => [$this->danger('×', $stderr), $this->danger('[fail]', $stderr)],
            default => [$this->accent('◆', $stderr), $this->accent('[info]', $stderr)],
        };
        return "{$marker} {$label} {$message}";
    }

    public function rule(bool $stderr = false): string
    {
        return $this->muted(str_repeat('─', 60), $stderr);
    }

    /** @return resource */
    private function input()
    {
        return $this->stdin ??= defined('STDIN') ? STDIN : fopen('php://stdin', 'rb');
    }

    /** @param resource $stream */
    private static function isTty($stream): bool
    {
        return function_exists('stream_isatty') && @stream_isatty($stream);
    }

    private static function colorEnabled(bool $tty): bool
    {
        $mode = getenv('PAM_COLOR');
        if ($mode === 'never' || getenv('NO_COLOR') !== false) {
            return false;
        }
        if ($mode === 'always') {
            return true;
        }
        return $tty && getenv('TERM') !== 'dumb';
    }
}
