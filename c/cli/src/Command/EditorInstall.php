<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Paths;

/** `pam editor:install [vscode|neovim|helix] [--force]` (port of src/editor.rs). */
final class EditorInstall implements Command
{
    private const HELIX_START = '# >>> PAM Native (managed by pam editor:install) >>>';
    private const HELIX_END = '# <<< PAM Native (managed by pam editor:install) <<<';

    public static function names(): array
    {
        return ['editor:install'];
    }

    public function run(array $args, Io $io): int
    {
        $editor = 'vscode';
        $force = false;
        $positional = false;
        foreach ($args as $argument) {
            if ($argument === '--force') {
                $force = true;
            } elseif (str_starts_with($argument, '-')) {
                throw new Fail("unknown editor:install option: {$argument}");
            } elseif (!$positional) {
                $editor = $argument;
                $positional = true;
            } else {
                throw new Fail('editor:install accepts one editor name');
            }
        }
        return match ($editor) {
            'vscode', 'code' => $this->vscode($force, $io),
            'neovim', 'nvim' => $this->neovim($force, $io),
            'helix', 'hx' => $this->helix($force, $io),
            default => throw new Fail('supported editors: vscode, neovim, helix'),
        };
    }

    private function vscode(bool $force, Io $io): int
    {
        $source = self::editorRoot() . '/vscode';
        $configured = getenv('PAM_VSCODE_EXTENSIONS');
        $extensions = $configured !== false ? $configured : self::home() . '/.vscode/extensions';
        $destination = Paths::join($extensions, self::extensionIdentifier($source));
        if (file_exists($destination)) {
            if (!$force) {
                throw new Fail("{$destination} already exists; use --force to replace this PAM extension");
            }
            try {
                Paths::remove($destination);
            } catch (Fail) {
                throw new Fail("cannot replace {$destination}: " . Paths::lastError());
            }
        }
        Paths::mkdir($extensions);
        self::copyTree($source, $destination);
        $io->line('Installed PAM Native language support for VS Code.');
        $io->line('Restart VS Code, then open a .pam file; formatting on save is enabled.');
        return 0;
    }

    private function neovim(bool $force, Io $io): int
    {
        $config = self::configuredDirectory('PAM_NEOVIM_CONFIG_DIR', 'nvim');
        $source = self::editorRoot() . '/neovim.lua';
        $destination = Paths::join($config, 'plugin/pam-native.lua');
        if (is_link($destination)) {
            throw new Fail("refusing to replace configuration symlink {$destination}");
        }
        if (file_exists($destination) && !is_file($destination)) {
            throw new Fail("configuration path is not a file: {$destination}");
        }
        if (file_exists($destination) && !$force) {
            throw new Fail("{$destination} already exists; use --force to replace the PAM-managed file");
        }
        self::writeAtomic($destination, Paths::read($source));
        $io->line("Installed PAM Native language support for Neovim at {$config}.");
        $io->line('Restart Neovim, then open a .pam file.');
        return 0;
    }

    private function helix(bool $force, Io $io): int
    {
        $config = self::configuredDirectory('PAM_HELIX_CONFIG_DIR', 'helix');
        $snippet = Paths::read(self::editorRoot() . '/helix-languages.toml');
        $destination = Paths::join($config, 'languages.toml');
        if (is_link($destination)) {
            throw new Fail("refusing to modify configuration symlink {$destination}");
        }
        if (file_exists($destination) && !is_file($destination)) {
            throw new Fail("configuration path is not a file: {$destination}");
        }
        $existing = is_file($destination) ? Paths::read($destination) : '';
        $managed = self::HELIX_START . "\n" . rtrim($snippet, "\n") . self::HELIX_END . "\n";
        $start = strpos($existing, self::HELIX_START);
        if ($start !== false) {
            if (!$force) {
                throw new Fail("PAM Native is already configured in {$destination}; use --force to refresh its managed block");
            }
            $relativeEnd = strpos(substr($existing, $start), self::HELIX_END);
            if ($relativeEnd === false) {
                throw new Fail("{$destination} contains an incomplete PAM managed block");
            }
            $end = $start + $relativeEnd + strlen(self::HELIX_END);
            $updated = substr($existing, 0, $start) . $managed . ltrim(substr($existing, $end), "\r\n");
        } else {
            $updated = $existing;
            if ($updated !== '' && !str_ends_with($updated, "\n")) {
                $updated .= "\n";
            }
            if ($updated !== '') {
                $updated .= "\n";
            }
            $updated .= $managed;
        }
        self::writeAtomic($destination, $updated);
        $io->line("Installed PAM Native language support for Helix at {$destination}.");
        $io->line('Restart Helix, then open a .pam file.');
        return 0;
    }

    private static function extensionIdentifier(string $source): string
    {
        $path = $source . '/package.json';
        $manifest = json_decode(Paths::read($path), true);
        if (!is_array($manifest)) {
            throw new Fail("invalid {$path}: " . json_last_error_msg());
        }
        $field = static function (string $name) use ($manifest): string {
            $value = $manifest[$name] ?? null;
            if (!is_string($value) || preg_match('/^[A-Za-z0-9._-]+$/', $value) !== 1) {
                throw new Fail("VS Code extension {$name} is missing or unsafe");
            }
            return $value;
        };
        return $field('publisher') . '.' . $field('name') . '-' . $field('version');
    }

    private static function configuredDirectory(string $environment, string $editor): string
    {
        $configured = getenv($environment);
        if ($configured !== false) {
            return $configured;
        }
        $xdg = getenv('XDG_CONFIG_HOME');
        if ($xdg !== false) {
            return Paths::join($xdg, $editor);
        }
        return self::home() . '/.config/' . $editor;
    }

    private static function writeAtomic(string $destination, string $contents): void
    {
        $parent = dirname($destination);
        Paths::mkdir($parent);
        $pid = getmypid();
        $temporary = "{$parent}/.pam-editor-{$pid}.tmp";
        if (file_exists($temporary)) {
            throw new Fail("temporary editor path already exists: {$temporary}");
        }
        Paths::write($temporary, $contents);
        $backup = "{$parent}/.pam-editor-{$pid}.backup";
        $hadDestination = file_exists($destination);
        if ($hadDestination) {
            if (file_exists($backup)) {
                @unlink($temporary);
                throw new Fail("temporary editor backup already exists: {$backup}");
            }
            if (!@rename($destination, $backup)) {
                throw new Fail("cannot stage {$destination} for replacement: " . Paths::lastError());
            }
        }
        if (!@rename($temporary, $destination)) {
            $error = Paths::lastError();
            if ($hadDestination) {
                @rename($backup, $destination);
            }
            @unlink($temporary);
            throw new Fail("cannot install {$destination}: {$error}");
        }
        if ($hadDestination && !@unlink($backup)) {
            throw new Fail("cannot remove {$backup}: " . Paths::lastError());
        }
    }

    private static function editorRoot(): string
    {
        $candidates = [];
        $native = getenv('PAM_NATIVE_HOME');
        if ($native !== false) {
            $candidates[] = Paths::join($native, 'editors');
        }
        $bin = dirname(Paths::binary());
        $candidates[] = $bin . '/../share/pam/native/editors';
        $candidates[] = $bin . '/../lib/pam/native/editors';
        foreach ($candidates as $candidate) {
            if (is_file($candidate . '/vscode/package.json')) {
                return $candidate;
            }
        }
        throw new Fail('PAM Native editor assets were not found; set PAM_NATIVE_HOME to the SDK directory');
    }

    private static function home(): string
    {
        $home = getenv('HOME');
        if ($home === false) {
            $home = getenv('USERPROFILE');
        }
        if ($home === false) {
            throw new Fail('cannot locate the user profile for VS Code extensions');
        }
        return $home;
    }

    private static function copyTree(string $source, string $destination): void
    {
        Paths::mkdir($destination);
        $entries = @scandir($source);
        if ($entries === false) {
            throw new Fail("cannot read {$source}: " . Paths::lastError());
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $from = "{$source}/{$entry}";
            $to = "{$destination}/{$entry}";
            if (is_link($from)) {
                throw new Fail("editor asset {$from} must be a regular file or directory");
            } elseif (is_dir($from)) {
                self::copyTree($from, $to);
            } elseif (is_file($from)) {
                if (!@copy($from, $to)) {
                    throw new Fail("cannot copy {$to}: " . Paths::lastError());
                }
            } else {
                throw new Fail("editor asset {$from} must be a regular file or directory");
            }
        }
    }
}
