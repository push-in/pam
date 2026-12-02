<?php

declare(strict_types=1);

namespace Pam\Cli;

/** Test scaffolding (replaced by part A). out()/err() write the bytes verbatim. */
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
        if ($mode === 'never' || getenv('NO_COLOR') !== false || getenv('TERM') === 'dumb') {
            return false;
        }
        return $mode === 'always' || stream_isatty($stream);
    }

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
        return stream_isatty(STDOUT);
    }

    private function paint(string $value, string $code): string
    {
        return $this->outColor ? "\033[{$code}m{$value}\033[0m" : $value;
    }

    public function brand(string $value): string { return $this->paint($value, '1;96'); }
    public function danger(string $value): string { return $this->paint($value, '1;91'); }
    public function muted(string $value): string { return $this->paint($value, '2;37'); }
    public function success(string $value): string { return $this->paint($value, '1;92'); }
    public function command(string $value): string { return $this->paint($value, '1;96'); }
}
