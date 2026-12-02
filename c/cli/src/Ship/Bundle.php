<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

use Pam\Cli\Io;

/**
 * `pam build`: a self-contained production bundle (port of src/commands.rs
 * `build`).
 *
 * The Rust bundle held the Rust `pam` (PHP runtime prelude compiled in),
 * lib/libphp.so and nothing else, so it relied on host libraries and ran
 * without the bundled php.ini and extensions. The C `pam` derives its layout
 * from /proc/self/exe and loads the prelude from share/pam/runtime, so the
 * bundle is the install layout around the app:
 *
 *     app/                      the project (minus .git, .pam, .env, node_modules, target)
 *     bin/pam                   the C binary
 *     bin/pam-run               launcher: bin/pam app/<entry>
 *     lib/                      libphp and the libraries/extensions next to it
 *                               (a static pam: only the libraries left shared)
 *     etc/php.ini, etc/conf.d/  the runtime ini and extension list
 *     share/pam/runtime/*.php   the PAM runtime prelude
 *     manifest.json             pamVersion, target, entry, phpLibrary, files (sha256)
 */
final class Bundle
{
    private const SKIPPED = ['.git', '.pam', '.env', 'node_modules', 'target'];

    public static function build(string $project, string $output, string $entry, Io $io): int
    {
        if (file_exists($output) || is_link($output)) {
            throw Runtime::fail("refusing to overwrite build output {$output}; choose a new --output directory");
        }
        if (str_starts_with($entry, '/') || in_array('..', explode('/', $entry), true)) {
            throw Runtime::fail('build entry must be a relative path inside the project');
        }
        $entrySource = Runtime::join($project, $entry);
        if (!is_file($entrySource)) {
            throw Runtime::fail("build entry {$entrySource} is not a file");
        }
        if (is_file(Runtime::join($project, 'composer.json')) && !is_file(Runtime::join($project, 'vendor/autoload.php'))) {
            throw Runtime::fail('vendor/autoload.php is missing; run `pam composer install` before `pam build`');
        }

        $executable = Runtime::binary();
        $installRoot = Runtime::installRoot();
        $phpLibrary = self::linkedPhpLibrary($executable);
        $application = $output . '/app';
        $binaries = $output . '/bin';
        $libraries = $output . '/lib';
        foreach ([$application, $binaries, $libraries] as $directory) {
            if (!is_dir($directory) && !@mkdir($directory, 0777, true)) {
                throw Runtime::fail("cannot create {$output}: " . Runtime::osError(dirname($directory)));
            }
        }

        $projectRoot = Files::canonical($project)
            ?? throw Runtime::fail("cannot resolve project root {$project}: No such file or directory (os error 2)");
        $outputRoot = Files::canonical($output)
            ?? throw Runtime::fail("cannot resolve build output {$output}: No such file or directory (os error 2)");
        $active = [];
        self::copyProject($projectRoot, $project, $application, $outputRoot, $active);

        self::copyFile($executable, $binaries . '/pam', 0755);
        if ($phpLibrary !== null) {
            // libphp, its private libraries and lib/php/extensions travel together.
            self::copyTree(dirname($phpLibrary), $libraries);
            $phpLibraryManifest = 'lib/' . basename($phpLibrary);
        } else {
            // PHP is linked in: lib/ holds only the libraries left shared
            // (bin/pam finds them through its $ORIGIN/../lib rpath) and any
            // third-party extensions; the SDK's empty libphp.a link stub stays out.
            if (is_dir($installRoot . '/lib')) {
                self::copyTree($installRoot . '/lib', $libraries, ['libphp.a']);
            }
            $phpLibraryManifest = 'embedded';
        }
        if (is_dir($installRoot . '/etc')) {
            self::copyTree($installRoot . '/etc', $output . '/etc');
        }
        self::copyRuntime($installRoot, $output . '/share/pam/runtime');

        if (str_contains($entry, "'")) {
            throw Runtime::fail('build entry cannot contain a single quote');
        }
        $launcher = $binaries . '/pam-run';
        $script = "#!/bin/sh\nset -eu\nPAM_BUNDLE=\$(CDPATH= cd -- \"\$(dirname -- \"\$0\")/..\" && pwd)\n"
            . "export LD_LIBRARY_PATH=\"\$PAM_BUNDLE/lib\${LD_LIBRARY_PATH:+:\$LD_LIBRARY_PATH}\"\n"
            . "exec \"\$PAM_BUNDLE/bin/pam\" \"\$PAM_BUNDLE/app/{$entry}\" \"\$@\"\n";
        if (@file_put_contents($launcher, $script) === false) {
            throw Runtime::fail("cannot write {$launcher}: " . Runtime::osError(dirname($launcher)));
        }
        if (!@chmod($launcher, 0755)) {
            throw Runtime::fail('cannot mark launcher executable: ' . Runtime::osError($launcher));
        }

        $manifest = [
            'pamVersion' => Runtime::version(),
            'target' => Runtime::target(),
            'entry' => $entry,
            'phpLibrary' => $phpLibraryManifest,
            'files' => self::files($output),
        ];
        if (@file_put_contents($output . '/manifest.json', Json::encode($manifest)) === false) {
            throw Runtime::fail('cannot write build manifest: ' . Runtime::osError($output));
        }

        $io->out($io->success('● PRODUCTION BUNDLE READY') . "\n");
        $io->out($io->muted(str_repeat('─', 60)) . "\n");
        $io->out('  ' . $io->muted(str_pad('Output', 12)) . ' ' . $output . "\n");
        $io->out('  ' . $io->muted(str_pad('Launch', 12)) . ' ' . $output . "/bin/pam-run\n");
        return 0;
    }

    /** The libphp the binary loads, from `ldd` (null when PHP is linked in). */
    private static function linkedPhpLibrary(string $executable): ?string
    {
        $result = Runtime::capture(['ldd', $executable], null, 1 << 20);
        if ($result['code'] === -1) {
            throw Runtime::fail('cannot inspect linked libraries with ldd: ' . $result['stderr']);
        }
        if ($result['code'] !== 0) {
            throw Runtime::fail('ldd failed: ' . $result['stderr']);
        }
        foreach (explode("\n", $result['stdout']) as $line) {
            $line = trim($line);
            if (!str_starts_with($line, 'libphp')) {
                continue;
            }
            $parts = explode('=>', $line, 3);
            if (!isset($parts[1])) {
                return null;
            }
            $path = preg_split('/\s+/', trim($parts[1]))[0] ?? '';
            $real = $path === '' ? null : Files::canonical($path);
            return $real !== null && is_file($real) ? $real : null;
        }
        return null;
    }

    /** @param array<string, true> $active */
    private static function copyProject(string $projectRoot, string $source, string $destination, string $output, array &$active): void
    {
        $canonical = Files::canonical($source)
            ?? throw Runtime::fail("cannot resolve {$source}: No such file or directory (os error 2)");
        if (!Files::within($canonical, $projectRoot)) {
            throw Runtime::fail("build path escapes the project: {$source}");
        }
        if (isset($active[$canonical])) {
            throw Runtime::fail("build symlink cycle detected at {$source}");
        }
        $active[$canonical] = true;
        try {
            $entries = @scandir($source, SCANDIR_SORT_NONE);
            if ($entries === false) {
                throw Runtime::fail("cannot read {$source}: " . Runtime::osError($source));
            }
            foreach ($entries as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = $source . '/' . $name;
                if ($path === $output || Files::within($output, $path)) {
                    continue;
                }
                if (in_array($name, self::SKIPPED, true)) {
                    continue;
                }
                $target = $destination . '/' . $name;
                $stat = Files::lstat($path) ?? throw Runtime::fail("cannot read {$source}: No such file or directory (os error 2)");
                if (Files::isDirectory($stat)) {
                    if (!@mkdir($target)) {
                        throw Runtime::fail("cannot create {$target}: " . Runtime::osError($target));
                    }
                    self::copyProject($projectRoot, $path, $target, $output, $active);
                } elseif (Files::isRegular($stat)) {
                    self::copyFile($path, $target, $stat['mode'] & 0777);
                } elseif (Files::isSymlink($stat)) {
                    $resolved = Files::canonical($path)
                        ?? throw Runtime::fail("cannot resolve {$path}: No such file or directory (os error 2)");
                    if (!Files::within($resolved, $projectRoot) || Files::within($resolved, $output)) {
                        throw Runtime::fail("build symlink escapes the project: {$path}");
                    }
                    if (is_dir($resolved)) {
                        if (!@mkdir($target)) {
                            throw Runtime::fail("cannot create {$target}: " . Runtime::osError($target));
                        }
                        self::copyProject($projectRoot, $resolved, $target, $output, $active);
                    } elseif (is_file($resolved)) {
                        self::copyFile($resolved, $target, fileperms($resolved) & 0777);
                    } else {
                        throw Runtime::fail("unsupported build symlink: {$path}");
                    }
                }
            }
        } finally {
            unset($active[$canonical]);
        }
    }

    /** Copies a runtime directory, following symlinks (the build layout links lib/ and etc/). */
    /** @param list<string> $skipped top-level names left out */
    private static function copyTree(string $source, string $destination, array $skipped = []): void
    {
        if (!is_dir($destination) && !@mkdir($destination, 0755, true)) {
            throw Runtime::fail("cannot create {$destination}: " . Runtime::osError(dirname($destination)));
        }
        $entries = @scandir($source);
        if ($entries === false) {
            throw Runtime::fail("cannot read {$source}: " . Runtime::osError($source));
        }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..' || in_array($name, $skipped, true)) {
                continue;
            }
            $path = $source . '/' . $name;
            if (is_dir($path)) {
                self::copyTree($path, $destination . '/' . $name);
            } elseif (is_file($path)) {
                self::copyFile($path, $destination . '/' . $name, fileperms($path) & 0777);
            }
        }
    }

    /** The runtime prelude: the top-level files of share/pam/runtime (or $PAM_RUNTIME_DIR). */
    private static function copyRuntime(string $installRoot, string $destination): void
    {
        $override = getenv('PAM_RUNTIME_DIR');
        $source = is_string($override) && $override !== '' ? $override : $installRoot . '/share/pam/runtime';
        if (!is_dir($source)) {
            return;
        }
        if (!is_dir($destination) && !@mkdir($destination, 0755, true)) {
            throw Runtime::fail("cannot create {$destination}: " . Runtime::osError(dirname($destination)));
        }
        foreach (scandir($source) ?: [] as $name) {
            $path = $source . '/' . $name;
            if ($name[0] !== '.' && is_file($path)) {
                self::copyFile($path, $destination . '/' . $name, 0644);
            }
        }
    }

    private static function copyFile(string $source, string $target, int $mode): void
    {
        if (!@copy($source, $target)) {
            throw Runtime::fail("cannot copy {$source}: " . Runtime::osError($source));
        }
        @chmod($target, $mode);
    }

    /** @return list<array{path: string, bytes: int, sha256: string}> sorted by path */
    private static function files(string $root): array
    {
        $files = [];
        self::visit($root, $root, $files);
        usort($files, static fn (array $left, array $right): int => strcmp($left['path'], $right['path']));
        return $files;
    }

    /** @param list<array{path: string, bytes: int, sha256: string}> $files */
    private static function visit(string $root, string $directory, array &$files): void
    {
        $entries = @scandir($directory, SCANDIR_SORT_NONE);
        if ($entries === false) {
            throw Runtime::fail(Runtime::osError($directory));
        }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $directory . '/' . $name;
            $stat = Files::lstat($path);
            if ($stat !== null && Files::isDirectory($stat)) {
                self::visit($root, $path, $files);
            } elseif ($name !== 'manifest.json' && is_file($path)) {
                [$sha256, $bytes] = Files::sha256($path, null, "cannot hash {$path}: %s", '');
                $files[] = ['path' => substr($path, strlen($root) + 1), 'bytes' => $bytes, 'sha256' => $sha256];
            }
        }
    }
}
