<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

/** A TOML syntax or decoding error, already rendered with its source location (toml crate style). */
final class TomlError extends \RuntimeException
{
}
