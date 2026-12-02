<?php

declare(strict_types=1);

namespace Pam\Cli;

/**
 * Discovers the commands in src/Command/*.php (class Pam\Cli\Command\<Name>)
 * and maps every name and alias to its class.
 */
final class Registry
{
    /** @var array<string, class-string<Command>> */
    private array $commands = [];

    public function __construct(?string $directory = null)
    {
        $directory ??= __DIR__ . '/Command';
        $files = glob($directory . '/*.php') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $class = 'Pam\\Cli\\Command\\' . basename($file, '.php');
            if (!class_exists($class) || !is_subclass_of($class, Command::class) || !(new \ReflectionClass($class))->isInstantiable()) {
                continue;
            }
            foreach ($class::names() as $name) {
                if (isset($this->commands[$name])) {
                    throw new \LogicException("command {$name} is registered by {$this->commands[$name]} and {$class}");
                }
                $this->commands[$name] = $class;
            }
        }
    }

    public function find(string $name): ?Command
    {
        $class = $this->commands[$name] ?? null;
        return $class === null ? null : new $class();
    }

    public function has(string $name): bool
    {
        return isset($this->commands[$name]);
    }

    /** @return list<string> */
    public function names(): array
    {
        $names = array_keys($this->commands);
        sort($names, SORT_STRING);
        return $names;
    }
}
