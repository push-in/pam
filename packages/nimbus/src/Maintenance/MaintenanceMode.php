<?php

declare(strict_types=1);

namespace Nimbus\Maintenance;

/**
 * The maintenance state file shared by every worker of an application
 * (`storage/framework/down` by default, or `NIMBUS_MAINTENANCE_FILE`).
 *
 * `current()` is meant for every request: it stats the one file at most once per
 * `$recheckSeconds` per worker and parses the JSON only when the file changed (or
 * while its mtime is still the current second), so a running worker sees `down`
 * and `up` within a second. Writes go to a temporary
 * file renamed over the old one, so a worker never reads a half-written state.
 * A file that exists but cannot be parsed still means maintenance (plain 503).
 */
final class MaintenanceMode
{
    public const string DEFAULT_FILE = 'storage/framework/down';

    private const int MAXIMUM_BYTES = 65_536;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    private ?MaintenanceState $state = null;

    private ?string $signature = null;

    private ?float $checkedAt = null;

    /** @param (\Closure(): float)|null $clock Monotonic seconds; defaults to hrtime(). */
    public function __construct(
        private readonly string $file,
        private readonly float $recheckSeconds = 1.0,
        ?\Closure $clock = null,
    ) {
        if ($file === '' || str_contains($file, "\0")) {
            throw new \InvalidArgumentException('The maintenance file path is invalid.');
        }
        if ($recheckSeconds < 0) {
            throw new \InvalidArgumentException('The maintenance recheck interval cannot be negative.');
        }
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    /**
     * `NIMBUS_MAINTENANCE_FILE`, or `storage/framework/down` under `$root`. Pass the
     * application root (`bin/nimbus` does); the working directory is only the fallback.
     */
    public static function fromEnvironment(?string $root = null): self
    {
        $file = getenv('NIMBUS_MAINTENANCE_FILE');
        if (is_string($file) && $file !== '') {
            return new self($file);
        }
        return new self(rtrim($root ?? (getcwd() ?: '.'), '/') . '/' . self::DEFAULT_FILE);
    }

    public function file(): string
    {
        return $this->file;
    }

    /**
     * The active state, or null when the application is live.
     *
     * @phpstan-impure
     */
    public function current(): ?MaintenanceState
    {
        $now = ($this->clock)();
        if ($this->checkedAt !== null && $now - $this->checkedAt < $this->recheckSeconds) {
            return $this->state;
        }
        $this->checkedAt = $now;
        clearstatcache(true, $this->file);
        $stat = @stat($this->file);
        if ($stat === false) {
            $this->signature = null;
            return $this->state = null;
        }
        $signature = $stat['ino'] . ':' . $stat['mtime'] . ':' . $stat['size'];
        if ($signature === $this->signature) {
            return $this->state;
        }
        // mtime has whole seconds, and a rewrite can get the freed inode back with the
        // same size (same `since` second, fixed-length hash): only trust the signature
        // once the file is older than the current second, like git's racy-index rule.
        $this->signature = $stat['mtime'] < time() ? $signature : null;
        return $this->state = $this->read();
    }

    /** @phpstan-impure */
    public function active(): bool
    {
        return $this->current() !== null;
    }

    /** Writes `$state` atomically; every worker picks it up on its next check. */
    public function down(MaintenanceState $state): void
    {
        $directory = dirname($this->file);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException("Could not create {$directory}.");
        }
        $json = json_encode($state->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        $temporary = $this->file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($temporary, $json) !== strlen($json)) {
            @unlink($temporary);
            throw new \RuntimeException("Could not write {$temporary}.");
        }
        @chmod($temporary, 0644);
        if (!@rename($temporary, $this->file)) {
            @unlink($temporary);
            throw new \RuntimeException("Could not replace {$this->file}.");
        }
        $this->checkedAt = null;
    }

    /** Removes the state file; false when the application was already live. */
    public function up(): bool
    {
        $this->checkedAt = null;
        clearstatcache(true, $this->file);
        if (!is_file($this->file)) {
            return false;
        }
        if (!@unlink($this->file) && is_file($this->file)) {
            throw new \RuntimeException("Could not remove {$this->file}.");
        }
        return true;
    }

    private function read(): ?MaintenanceState
    {
        $contents = @file_get_contents($this->file, false, null, 0, self::MAXIMUM_BYTES);
        if ($contents === false && !is_file($this->file)) {
            // `up` removed it between the stat and the read.
            $this->signature = null;
            return null;
        }
        if (!is_string($contents) || $contents === '') {
            return MaintenanceState::fromArray(null);
        }
        try {
            return MaintenanceState::fromArray(json_decode($contents, true, 4, JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            return MaintenanceState::fromArray(null);
        }
    }
}
