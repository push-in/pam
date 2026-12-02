<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

use Pam\Cli\Io;

/**
 * Terminal styling bound to one stream (src/terminal.rs `Terminal`): the
 * color policy is Io's (per stream); this adds the stream choice so callers
 * write `$ui->line(...)` for stdout or stderr alike.
 */
final class Term
{
    private function __construct(private readonly Io $io, private readonly bool $stderr)
    {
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
        return function_exists('stream_isatty') && @stream_isatty($this->stderr ? STDERR : STDOUT);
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
        return $this->io->paint($value, $code, $this->stderr);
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
        if ($this->interactive()) {
            $this->write("\033[2J\033[H");
        }
    }
}
