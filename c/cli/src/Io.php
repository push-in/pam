<?php

declare(strict_types=1);

// Test scaffolding for part C; part A provides the real class.

namespace Pam\Cli;

final class Io
{
    private bool $outColor;
    private bool $errColor;

    public function __construct()
    {
        $this->outColor = self::color(STDOUT);
        $this->errColor = self::color(STDERR);
    }

    private static function color($stream): bool
    {
        $mode = getenv('PAM_COLOR');
        if ($mode === 'never' || getenv('NO_COLOR') !== false) {
            return false;
        }
        return $mode === 'always' || stream_isatty($stream);
    }

    /** Writes the text unchanged (no newline is added). */
    public function out(string $text): void
    {
        fwrite(STDOUT, $text);
    }

    public function err(string $text): void
    {
        fwrite(STDERR, $text);
    }

    public function interactive(): bool
    {
        return stream_isatty(STDIN) && stream_isatty(STDOUT);
    }

    private function paint(string $value, string $code): string
    {
        return $this->outColor ? "\033[{$code}m{$value}\033[0m" : $value;
    }

    public function brand(string $value): string { return $this->paint($value, '1;96'); }
    public function muted(string $value): string { return $this->paint($value, '2;37'); }
    public function success(string $value): string { return $this->paint($value, '1;92'); }
    public function danger(string $value): string { return $this->paint($value, '1;91'); }
    public function command(string $value): string { return $this->paint($value, '1;96'); }
}
