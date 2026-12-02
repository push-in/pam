<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Json;
use Pam\Cli\Paths;
use Pam\Cli\Process;
use Pam\Cli\Version;

/** `pam support [PATH] [--output FILE.json] [--manager]`: bounded redacted support report (port of src/support.rs). */
final class Support implements Command
{
    private const MAX_DOCTOR_BYTES = 256 * 1024;
    private const MAX_REPORT_BYTES = 512 * 1024;

    public static function names(): array
    {
        return ['support'];
    }

    public function run(array $args, Io $io): int
    {
        $target = '.';
        $targetSeen = false;
        $output = null;
        $includeManager = false;
        for ($i = 0, $count = count($args); $i < $count; $i++) {
            $argument = $args[$i];
            if ($argument === '--output') {
                if (!isset($args[$i + 1])) {
                    throw new Fail('--output requires a new JSON file path');
                }
                $output = $args[++$i];
            } elseif ($argument === '--manager') {
                $includeManager = true;
            } elseif (str_starts_with($argument, '-')) {
                throw new Fail("unknown support option: {$argument}");
            } elseif (!$targetSeen) {
                $target = $argument;
                $targetSeen = true;
            } else {
                throw new Fail('support accepts at most one project path');
            }
        }

        $resolved = realpath($target);
        if ($resolved === false) {
            throw new Fail('cannot resolve support target: No such file or directory (os error 2)');
        }
        $binary = Paths::binary();
        $doctor = Process::capture([$binary, 'doctor', '--json', $resolved]);
        if (strlen($doctor['stdout']) > self::MAX_DOCTOR_BYTES || strlen($doctor['stderr']) > self::MAX_DOCTOR_BYTES) {
            throw new Fail('support diagnostics exceed the 256 KiB safety limit');
        }
        $diagnostics = self::decode($doctor['stdout'], 'doctor returned invalid structured diagnostics');
        $secrets = [$resolved];
        $home = getenv('HOME');
        if ($home !== false) {
            $secrets[] = $home;
        }
        $diagnostics = self::redact($diagnostics, $secrets);

        $manager = null;
        $managerOk = true;
        if ($includeManager) {
            $snapshot = Process::capture([$binary, 'monit', '--json']);
            if (strlen($snapshot['stdout']) > self::MAX_DOCTOR_BYTES || strlen($snapshot['stderr']) > self::MAX_DOCTOR_BYTES) {
                throw new Fail('manager diagnostics exceed the 256 KiB safety limit');
            }
            $manager = self::redact(self::decode($snapshot['stdout'], 'manager returned invalid structured diagnostics'), $secrets);
            $managerOk = $snapshot['code'] === 0;
        }

        $success = $doctor['code'] === 0 && $managerOk;
        $report = Json::sorted([
            'schemaVersion' => 1,
            'resultCode' => $success ? 1 : 2,
            'surfaceCode' => 1,
            'generatedAtUnixMs' => (int) floor(microtime(true) * 1000),
            'pamVersion' => Version::current(),
            'host' => self::host(),
            'privacy' => [
                'redactionCode' => 1,
                'includesEnvironment' => false,
                'includesFileContents' => false,
                'includesNetworkData' => false,
                'includesProcessMetadata' => $includeManager,
                'includesLogContents' => false,
                'pathToken' => '$PROJECT',
            ],
            'diagnosticsSha256' => hash('sha256', Json::compact($diagnostics)),
            'diagnostics' => $diagnostics,
            'managerSha256' => $manager === null ? null : hash('sha256', Json::compact($manager)),
            'manager' => $manager,
        ]);
        $bytes = Json::pretty($report);
        if (strlen($bytes) > self::MAX_REPORT_BYTES) {
            throw new Fail('support report exceeds the 512 KiB safety limit');
        }
        if ($output !== null) {
            self::writeNewPrivate($output, $bytes);
            $io->line("Wrote redacted PAM support report to {$output}");
        } else {
            $io->line($bytes);
        }
        return $success ? 0 : 1;
    }

    /** Parsed serde Value: sorted keys, `{}` kept as objects. */
    private static function decode(string $json, string $what): mixed
    {
        try {
            $value = json_decode($json, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $error) {
            throw new Fail("{$what}: {$error->getMessage()}");
        }
        return Json::sorted(self::arrays($value));
    }

    private static function arrays(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $fields = get_object_vars($value);
            return $fields === [] ? new \stdClass() : array_map(self::arrays(...), $fields);
        }
        return is_array($value) ? array_map(self::arrays(...), $value) : $value;
    }

    /** Replaces the project path with $PROJECT and $HOME in every string value. */
    private static function redact(mixed $value, array $secrets): mixed
    {
        if (is_string($value)) {
            foreach ($secrets as $index => $secret) {
                if ($secret !== '') {
                    $value = str_replace($secret, $secret === $secrets[0] ? '$PROJECT' : '$HOME', $value);
                }
            }
            return $value;
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::redact($item, $secrets), $value);
        }
        return $value;
    }

    /** @return array{architectureCode: int, osCode: int} */
    private static function host(): array
    {
        $os = match (PHP_OS_FAMILY) {
            'Linux' => 1,
            'Darwin' => 2,
            'Windows' => 3,
            default => throw new Fail('unsupported support-report operating system: ' . strtolower(PHP_OS_FAMILY)),
        };
        $machine = php_uname('m');
        $architecture = match ($machine) {
            'x86_64', 'amd64', 'AMD64' => 1,
            'aarch64', 'arm64' => 2,
            default => throw new Fail("unsupported support-report architecture: {$machine}"),
        };
        return ['architectureCode' => $architecture, 'osCode' => $os];
    }

    private static function writeNewPrivate(string $path, string $bytes): void
    {
        $name = basename($path);
        $dot = strrpos($name, '.');
        if ($dot === false || $dot === 0 || substr($name, $dot + 1) !== 'json') {
            throw new Fail('support output must use the .json extension');
        }
        $parent = dirname($path);
        if ($parent !== '.' && $parent !== '' && !is_dir($parent) && !@mkdir($parent, 0777, true) && !is_dir($parent)) {
            throw new Fail('cannot create support output directory: ' . Paths::lastError());
        }
        $mask = umask(0077);
        $file = @fopen($path, 'xb');
        umask($mask);
        if ($file === false) {
            $reason = file_exists($path) || is_link($path) ? 'File exists (os error 17)' : Paths::lastError();
            throw new Fail("cannot create new support report {$path}: {$reason}");
        }
        @chmod($path, 0600);
        $written = fwrite($file, $bytes . "\n");
        $synced = fflush($file) && fsync($file);
        fclose($file);
        if ($written !== strlen($bytes) + 1 || !$synced) {
            throw new Fail('cannot persist support report: ' . Paths::lastError());
        }
    }
}
