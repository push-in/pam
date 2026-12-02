<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

use Pam\Cli\Io;

/**
 * Terminal styling with the Rust `Terminal` semantics (src/terminal.rs):
 * color only on a TTY, never with NO_COLOR, TERM=dumb or PAM_COLOR=never.
 * Every line of output from part B goes through line()/write(), so the
 * Io contract (out()/err() write bytes verbatim) is adapted in one place.
 */
final class Term
{
    private bool $color;
    private bool $interactive;

    private function __construct(private readonly Io $io, private readonly bool $stderr)
    {
        $stream = $stderr ? STDERR : STDOUT;
        $this->interactive = @stream_isatty($stream);
        $mode = getenv('PAM_COLOR');
        $this->color = ($this->interactive || $mode === 'always')
            && getenv('NO_COLOR') === false
            && getenv('TERM') !== 'dumb'
            && $mode !== 'never';
    }

    public static function stdout(Io $io): self
    {
        return new self($io, false);
    }

    public static function stderr(Io $io): self
    {
        return new self($io, true);
    }

    public function interactive(): bool
    {
        return $this->interactive;
    }

    public function write(string $text): void
    {
        $this->stderr ? $this->io->err($text) : $this->io->out($text);
    }

    public function line(string $text = ''): void
    {
        $this->write($text . "\n");
    }

    private function paint(string $value, string $code): string
    {
        return $this->color ? "\033[{$code}m{$value}\033[0m" : $value;
    }

    public function brand(string $value): string { return $this->paint($value, '1;96'); }
    public function heading(string $value): string { return $this->paint($value, '1;97'); }
    public function accent(string $value): string { return $this->paint($value, '96'); }
    public function muted(string $value): string { return $this->paint($value, '2;37'); }
    public function success(string $value): string { return $this->paint($value, '1;92'); }
    public function warning(string $value): string { return $this->paint($value, '1;93'); }
    public function danger(string $value): string { return $this->paint($value, '1;91'); }
    public function command(string $value): string { return $this->paint($value, '1;96'); }

    public function status(string $state, string $message): string
    {
        [$marker, $label] = match ($state) {
            'ok' => [$this->success('●'), $this->success('[ok]')],
            'warn' => [$this->warning('▲'), $this->warning('[warn]')],
            'fail' => [$this->danger('×'), $this->danger('[fail]')],
            default => [$this->accent('◆'), $this->accent('[info]')],
        };
        return "{$marker} {$label} {$message}";
    }

    public function rule(): string
    {
        return $this->muted('────────────────────────────────────────────────────────────');
    }

    public function clearScreen(): void
    {
        if ($this->interactive) {
            $this->write("\033[2J\033[H");
        }
    }
}
