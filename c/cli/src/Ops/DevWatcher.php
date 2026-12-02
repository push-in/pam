<?php

declare(strict_types=1);

namespace Pam\Cli\Ops;

/**
 * File watcher of `pam dev` (src/dev.rs semantics).
 *
 * Watched: *.php, .env, composer.json and composer.lock under the root,
 * skipping .git, .idea, .pam, dist, node_modules, storage, target, vendor and
 * bootstrap/cache. Symlinks are neither followed nor watched (Rust
 * DirEntry::file_type() semantics).
 *
 * With the pam_cli module this is event driven (one inotify descriptor, one
 * watch per directory, no polling): the caller blocks in stream_select() on
 * stream(), so an idle session costs no CPU. Without it the watcher falls
 * back to the Rust behavior: a fingerprint snapshot every 250 ms.
 */
final class DevWatcher
{
    public const POLL_INTERVAL = 0.25;

    private const IN_MODIFY = 0x2;
    private const IN_ATTRIB = 0x4;
    private const IN_CLOSE_WRITE = 0x8;
    private const IN_MOVED_FROM = 0x40;
    private const IN_MOVED_TO = 0x80;
    private const IN_CREATE = 0x100;
    private const IN_DELETE = 0x200;
    private const IN_DELETE_SELF = 0x400;
    private const IN_MOVE_SELF = 0x800;
    private const IN_Q_OVERFLOW = 0x4000;
    private const IN_IGNORED = 0x8000;
    private const IN_ONLYDIR = 0x1000000;
    private const IN_DONT_FOLLOW = 0x2000000;
    private const IN_ISDIR = 0x40000000;
    private const MASK = self::IN_MODIFY | self::IN_ATTRIB | self::IN_CLOSE_WRITE | self::IN_MOVED_FROM | self::IN_MOVED_TO
        | self::IN_CREATE | self::IN_DELETE | self::IN_DELETE_SELF | self::IN_MOVE_SELF | self::IN_ONLYDIR | self::IN_DONT_FOLLOW;
    private const MAX_WATCHES = 65536;

    /** @var resource|null */
    private $inotify = null;
    /** @var array<int, string> watch descriptor => directory */
    private array $directories = [];
    /** @var array<string, int> directory => watch descriptor */
    private array $watches = [];
    /** @var array<string, string>|null poll mode baseline */
    private ?array $files = null;
    private string $buffer = '';
    private bool $pending = false;

    /** @throws \RuntimeException "cannot watch <dir>: <reason>" */
    public function __construct(private readonly string $root, bool $events = true)
    {
        if ($events && function_exists('pam_cli_inotify_init')) {
            $stream = @pam_cli_inotify_init();
            if (is_resource($stream)) {
                stream_set_read_buffer($stream, 0);
                $this->inotify = $stream;
                if (!$this->watchTree($this->root, true)) {
                    $this->close();
                }
            }
        }
        if ($this->inotify === null) {
            $this->files = $this->snapshot();
        }
    }

    public function close(): void
    {
        if ($this->inotify !== null) {
            fclose($this->inotify);
            $this->inotify = null;
            $this->directories = $this->watches = [];
        }
    }

    public function eventDriven(): bool
    {
        return $this->inotify !== null;
    }

    /** @return resource|null the descriptor to select on (event mode) */
    public function stream()
    {
        return $this->inotify;
    }

    /** True when watched files changed since the last call (consumes pending events). */
    public function changed(): bool
    {
        if ($this->inotify === null) {
            $current = $this->snapshot();
            if ($current === $this->files) {
                return false;
            }
            $this->files = $current;
            return true;
        }
        $this->drain();
        $changed = $this->pending;
        $this->pending = false;
        return $changed;
    }

    /** After the debounce: absorb the burst of events so it does not trigger a second reload. */
    public function settle(): void
    {
        $this->changed();
    }

    private function drain(): void
    {
        while (true) {
            $chunk = @fread($this->inotify, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $this->buffer .= $chunk;
        }
        $offset = 0;
        $length = strlen($this->buffer);
        while ($length - $offset >= 16) {
            ['wd' => $wd, 'mask' => $mask, 'len' => $nameLength] = unpack('lwd/Lmask/Lcookie/Llen', $this->buffer, $offset);
            if ($length - $offset < 16 + $nameLength) {
                break;
            }
            $name = rtrim(substr($this->buffer, $offset + 16, $nameLength), "\0");
            $offset += 16 + $nameLength;
            $this->event($wd, $mask, $name);
        }
        $this->buffer = (string) substr($this->buffer, $offset);
    }

    private function event(int $wd, int $mask, string $name): void
    {
        if (($mask & self::IN_Q_OVERFLOW) !== 0) {
            // Events were lost: rebuild every watch and assume a change.
            $this->pending = true;
            foreach ($this->watches as $wdToRemove) {
                @pam_cli_inotify_rm_watch($this->inotify, $wdToRemove);
            }
            $this->directories = $this->watches = [];
            $this->watchTree($this->root, false);
            return;
        }
        $directory = $this->directories[$wd] ?? null;
        if ($directory === null) {
            return;
        }
        if (($mask & self::IN_IGNORED) !== 0) {
            unset($this->directories[$wd], $this->watches[$directory]);
            return;
        }
        if (($mask & (self::IN_DELETE_SELF | self::IN_MOVE_SELF)) !== 0) {
            if ($directory === $this->root) {
                $this->pending = true;
            }
            return;
        }
        if ($name === '') {
            return;
        }
        $path = "{$directory}/{$name}";
        if (($mask & self::IN_ISDIR) !== 0) {
            if (self::ignoredDirectory($path)) {
                return;
            }
            if (($mask & (self::IN_CREATE | self::IN_MOVED_TO)) !== 0) {
                // A new directory: watch it, and count it as a change when it already holds watched files.
                if (!is_link($path) && is_dir($path)) {
                    $this->watchTree($path, false);
                    if ($this->containsWatchedFile($path)) {
                        $this->pending = true;
                    }
                }
            } elseif (($mask & (self::IN_DELETE | self::IN_MOVED_FROM)) !== 0) {
                $this->forgetTree($path);
                $this->pending = true;
            }
            return;
        }
        if (self::watchedFile($name)) {
            $this->pending = true;
        }
    }

    /** Adds watches below $directory. Returns false (event mode unusable) when the watch limit is reached. */
    private function watchTree(string $directory, bool $initial): bool
    {
        $stack = [$directory];
        while ($stack !== []) {
            $current = array_pop($stack);
            if (count($this->watches) >= self::MAX_WATCHES) {
                return false;
            }
            $wd = @pam_cli_inotify_add_watch($this->inotify, $current, self::MASK);
            if (!is_int($wd)) {
                $message = error_get_last()['message'] ?? '';
                if (str_contains($message, 'No space left')) {
                    return false; // inotify watch limit: fall back to polling
                }
                if ($initial || str_contains($message, 'Permission denied')) {
                    throw new \RuntimeException("cannot watch {$current}: " . Args::osError($current));
                }
                continue; // vanished meanwhile
            }
            $this->directories[$wd] = $current;
            $this->watches[$current] = $wd;
            $entries = @scandir($current);
            if ($entries === false) {
                throw new \RuntimeException("cannot watch {$current}: " . Args::osError($current));
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = "{$current}/{$entry}";
                if (!is_link($path) && is_dir($path) && !self::ignoredDirectory($path)) {
                    $stack[] = $path;
                }
            }
        }
        return true;
    }

    private function forgetTree(string $directory): void
    {
        foreach ($this->watches as $path => $wd) {
            if ($path === $directory || str_starts_with($path, "{$directory}/")) {
                @pam_cli_inotify_rm_watch($this->inotify, $wd);
                unset($this->watches[$path], $this->directories[$wd]);
            }
        }
    }

    private function containsWatchedFile(string $directory): bool
    {
        $files = [];
        $this->visit($directory, $files, false);
        return $files !== [];
    }

    /** snapshot(): path => fingerprint (size, mtime, ctime, inode) of every watched file. @return array<string, string> */
    private function snapshot(): array
    {
        $files = [];
        $this->visit($this->root, $files, true);
        ksort($files, SORT_STRING);
        return $files;
    }

    private function visit(string $directory, array &$files, bool $strict): void
    {
        $entries = @scandir($directory);
        if ($entries === false) {
            if ($strict) {
                throw new \RuntimeException("cannot watch {$directory}: " . Args::osError($directory));
            }
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = "{$directory}/{$entry}";
            $stat = @lstat($path);
            if ($stat === false) {
                continue;
            }
            $type = $stat['mode'] & 0170000;
            if ($type === 0040000) {
                if (!self::ignoredDirectory($path)) {
                    $this->visit($path, $files, $strict);
                }
            } elseif ($type === 0100000 && self::watchedFile($entry)) {
                $files[$path] = "{$stat['size']}:{$stat['mtime']}:{$stat['ctime']}:{$stat['ino']}";
            }
        }
    }

    private static function ignoredDirectory(string $path): bool
    {
        $name = basename($path);
        return in_array($name, ['.git', '.idea', '.pam', 'dist', 'node_modules', 'storage', 'target', 'vendor'], true)
            || ($name === 'cache' && basename(dirname($path)) === 'bootstrap');
    }

    private static function watchedFile(string $name): bool
    {
        return str_ends_with($name, '.php') && strlen($name) > 4
            || in_array($name, ['.env', 'composer.json', 'composer.lock'], true);
    }
}
