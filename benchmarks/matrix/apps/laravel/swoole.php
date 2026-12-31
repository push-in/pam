<?php

declare(strict_types=1);

// Laravel Octane's Swoole server, as `php artisan octane:start --server=swoole`
// starts it: Octane's own StartSwooleCommand, with the matrix's port and worker
// count, no task workers (no route uses them) and no worker recycling
// (`--max-requests`, as MAX_REQUESTS does for FrankenPHP). The Swoole options
// are Octane's defaults. Octane runs vendor/laravel/octane/bin/swoole-server in
// a child PHP, which reads the matrix's php.ini through PHPRC (lib/servers.sh).
//
// The one change: the "Server running" banner is plain text. Octane renders it
// with Termwind, which needs ext-dom, and the matrix's PHP (the PHP-FPM build)
// has no DOM; the banner is printed after the server has started, so the
// command would stop the server it just started.

use Illuminate\Contracts\Console\Kernel;
use Laravel\Octane\Commands\StartSwooleCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__ . '/vendor/autoload.php';

$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$command = new class extends StartSwooleCommand {
    protected function writeServerRunningMessage()
    {
        $this->output->writeln('Server running on http://' . $this->getHost() . ':' . $this->getPort());
    }
};
$command->setLaravel($app);

exit($command->run(new ArrayInput([
    '--host' => '127.0.0.1',
    '--port' => getenv('BENCH_PORT') ?: '8000',
    '--workers' => getenv('BENCH_WORKERS') ?: '4',
    '--task-workers' => '0',
    '--max-requests' => '1000000000',
]), new ConsoleOutput()));
