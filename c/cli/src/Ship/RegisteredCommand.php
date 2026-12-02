<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

/** A `pam.json` or Composer-package command (Rust `RegisteredCommand`). */
final class RegisteredCommand
{
    /**
     * @param bool $script true for a PHP script, false for an executable
     * @param list<string> $arguments
     * @param array<string, string> $environment
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly bool $script,
        public readonly string $target,
        public readonly array $arguments,
        public readonly array $environment,
    ) {
    }
}
