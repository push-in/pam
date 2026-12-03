<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Ops\Errors;
use Pam\Cli\Ops\Executable;
use Pam\Cli\Ops\Fs;
use Pam\Cli\Ops\Json;
use Pam\Cli\Ops\Proc;

/**
 * pamd client side (src/process_manager.rs run(), ensure_daemon, start_daemon,
 * daemon_request, daemon_execute).
 *
 * Protocol (schema 1) over the 0600 Unix socket: the client writes one
 * DaemonRequest JSON object and shuts down its write side; pamd answers one
 * DaemonResponse JSON line and closes.
 */
final class Daemon
{
    public const PING = 1;
    public const STOP = 2;
    public const EXECUTE = 3;
    public const MAX_MESSAGE_BYTES = 16384;
    public const MAX_RESPONSE_BYTES = 2097152;

    /**
     * process_manager::run(): daemon-managed commands go through pamd unless
     * interactive (`up --attach`, `logs --follow`); others run here.
     *
     * @param list<string> $args
     */
    public static function dispatch(string $command, array $args, Io $io, LocalCommand $local): int
    {
        $interactive = ($command === 'up' && in_array('--attach', $args, true))
            || ($command === 'logs' && (in_array('--follow', $args, true) || in_array('-f', $args, true)));
        if (Commands::daemonManaged($command) && !$interactive) {
            return self::guard(static function () use ($command, $args, $io): int {
                self::ensure();
                return self::execute($command, $args, $io);
            });
        }
        return self::runLocal($local, $args, $io);
    }

    /** Runs a command body, turning plain runtime errors into CLI command errors (PAM-E005). */
    public static function runLocal(LocalCommand $local, array $args, Io $io): int
    {
        return self::guard(static fn (): int => $local->local($args, $io));
    }

    /** @param callable(): int $body */
    public static function guard(callable $body): int
    {
        try {
            return $body();
        } catch (Fail $failure) {
            throw $failure;
        } catch (\RuntimeException $error) {
            throw Errors::command($error->getMessage());
        }
    }

    public static function ensure(): void
    {
        try {
            self::request(self::PING);
        } catch (\RuntimeException) {
            self::start();
        }
    }

    /** start_daemon(): `pam __pamd` in a new session, logs under <state>/logs. */
    public static function start(): array
    {
        $paths = Paths::load();
        $stderr = Fs::secureAppendPath("{$paths->logs}/pamd.error.log");
        $stdout = Fs::secureAppendPath("{$paths->logs}/pamd.out.log");
        try {
            $pid = Proc::spawn([...Executable::self(), '__pamd'], null, null, [0 => '/dev/null', 1 => $stdout, 2 => $stderr], true);
        } catch (\RuntimeException $error) {
            throw new \RuntimeException("cannot start pamd: {$error->getMessage()}");
        }
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            try {
                return self::request(self::PING);
            } catch (\RuntimeException) {
                Proc::wait($pid);
                usleep(50000);
            }
        }
        throw new \RuntimeException('pamd did not become ready; inspect pamd.error.log');
    }

    /** daemon_request(): ping or stop. @throws \RuntimeException */
    public static function request(int $operation): array
    {
        $stream = self::connect();
        fwrite($stream, Json::encode([
            'schemaVersion' => 1,
            'operationCode' => $operation,
            'command' => null,
            'arguments' => [],
            'workingDirectory' => null,
        ]) . "\n");
        stream_socket_shutdown($stream, STREAM_SHUT_WR);
        $response = self::readResponse($stream);
        if ($response['schemaVersion'] !== 1 || !$response['ok']) {
            throw new \RuntimeException($response['message']);
        }
        return $response;
    }

    /** daemon_execute(). @param list<string> $args */
    public static function execute(string $command, array $args, Io $io): int
    {
        foreach ($args as $argument) {
            if (!mb_check_encoding($argument, 'UTF-8')) {
                throw new \RuntimeException('pamd arguments must be UTF-8');
            }
        }
        $cwd = getcwd();
        if ($cwd === false) {
            throw new \RuntimeException('No such file or directory (os error 2)');
        }
        $bytes = Json::encode([
            'schemaVersion' => 1,
            'operationCode' => self::EXECUTE,
            'command' => $command,
            'arguments' => array_values($args),
            'workingDirectory' => $cwd,
        ]);
        if (strlen($bytes) > self::MAX_MESSAGE_BYTES) {
            throw new \RuntimeException('daemon request exceeds size limit');
        }
        $stream = self::connect();
        fwrite($stream, $bytes);
        stream_socket_shutdown($stream, STREAM_SHUT_WR);
        $response = self::readResponse($stream);
        if ($response['schemaVersion'] !== 1 || !$response['ok']) {
            throw new \RuntimeException($response['message']);
        }
        if ($response['stdout'] !== '') {
            $io->out($response['stdout']);
        }
        if ($response['stderr'] !== '') {
            $io->err($response['stderr']);
        }
        return $response['exitCode'];
    }

    /** @return resource */
    private static function connect()
    {
        $path = Paths::daemonSocket();
        if (strlen($path) >= Paths::SUN_PATH_LENGTH) {
            throw new \RuntimeException('cannot connect to pamd: path must be shorter than SUN_LEN');
        }
        $stream = @stream_socket_client("unix://{$path}", $errno, $error, 5.0);
        if ($stream === false) {
            $reason = match (true) {
                $errno === 2 || str_contains($error, 'No such file') => 'No such file or directory (os error 2)',
                $errno === 111 || str_contains($error, 'refused') => 'Connection refused (os error 111)',
                default => "{$error} (os error {$errno})",
            };
            throw new \RuntimeException("cannot connect to pamd: {$reason}");
        }
        stream_set_timeout($stream, 600);
        return $stream;
    }

    /** read_daemon_response(): at most 2 MiB, one JSON object. */
    private static function readResponse($stream): array
    {
        $bytes = stream_get_contents($stream, self::MAX_RESPONSE_BYTES + 1);
        fclose($stream);
        if ($bytes === false) {
            throw new \RuntimeException('cannot read the pamd response');
        }
        if (strlen($bytes) > self::MAX_RESPONSE_BYTES) {
            throw new \RuntimeException('daemon response exceeds 2 MiB');
        }
        try {
            $response = Json::decode($bytes);
        } catch (\JsonException $error) {
            throw new \RuntimeException($bytes === '' ? 'EOF while parsing a value at line 1 column 0' : $error->getMessage());
        }
        if (!is_array($response) || !is_int($response['schemaVersion'] ?? null) || !is_bool($response['ok'] ?? null)
            || !is_int($response['pid'] ?? null) || !is_string($response['message'] ?? null)) {
            throw new \RuntimeException('invalid pamd response');
        }
        return $response + ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
    }
}
