<?php

declare(strict_types=1);

namespace Pam\Cli\Observe;

use Pam\Cli\Composer;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Json;

/**
 * Request to boot an application script at global scope, then report on the
 * loaded runtime (inspect, routes, diagnostics and its sections).
 *
 * Thrown by the observe commands and handled by bin/pam-cli.php: the script
 * must be `require`d from the global scope so its top-level variables are
 * globals, exactly as when `pam` runs it as the main script.
 */
final class BootScript extends \Exception
{
    private ?\Throwable $error = null;
    private int $bufferLevel = 0;

    /**
     * @param string $report runtimeInfo, routesInfo or runtimeDiagnostics
     * @param list<string> $arguments script arguments
     */
    public function __construct(
        public readonly string $script,
        private readonly array $arguments,
        private readonly string $report,
        private readonly ?string $section,
        private readonly Io $io,
    ) {
        parent::__construct('boot ' . $script);
    }

    /** Loads Composer for the script and silences its output (execute_file_quiet). */
    public function begin(): void
    {
        $argv = [$this->script, ...$this->arguments];
        $_SERVER['argv'] = $GLOBALS['argv'] = $argv;
        $_SERVER['argc'] = $GLOBALS['argc'] = count($argv);
        $_SERVER['SCRIPT_FILENAME'] = $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $this->script;
        $composer = Composer::discover($this->script);
        if ($composer !== null && is_file($composer['autoload'])) {
            require_once $composer['autoload'];
        }
        ob_start();
        $this->bufferLevel = ob_get_level();
    }

    public function end(?\Throwable $error): void
    {
        while (ob_get_level() >= $this->bufferLevel && ob_get_level() > 0) {
            ob_end_clean();
        }
        $this->error = $error;
    }

    /** Prints the report (or the failure) and returns the exit code. */
    public function finish(): int
    {
        try {
            if ($this->error !== null) {
                $this->io->err(sprintf(
                    "PHP Fatal error:  Uncaught %s: %s in %s:%d\n",
                    $this->error::class,
                    $this->error->getMessage(),
                    $this->error->getFile(),
                    $this->error->getLine(),
                ));
                throw new Fail('PHP script exited with status 255');
            }
            $what = match ($this->report) {
                'runtimeInfo' => 'runtime information from PHP',
                'routesInfo' => 'route information',
                default => 'runtime diagnostics from PHP',
            };
            $json = \Pam\Internal\Runtime::{$this->report}();
            $value = Json::decode($json, $what);
            if ($this->report === 'runtimeInfo') {
                // a struct on the Rust side: declaration order, serialized as is
                $this->io->line(Json::pretty($value));
                return 0;
            }
            $value = Json::sorted($value);
            if ($this->section !== null && is_array($value) && array_key_exists($this->section, $value)) {
                $value = $value[$this->section];
            }
            $this->io->line(Json::pretty($value));
            return 0;
        } catch (Fail $failure) {
            return $failure->report($this->io);
        }
    }
}
