<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\Shared\Table;

$port = (int) (getenv('PAM_PORT') ?: 3000);
$bootPid = getmypid();

// Anonymous: allocated now, shared with the workers forked afterwards.
$boot = new Table(64);
$boot->column('n', Table::TYPE_INT);
$boot->create();

// Named: attached lazily in each worker; the cluster master owns the segment.
function named(): Table
{
    static $table = null;
    if ($table === null) {
        $table = new Table(256, 0.2, 'e2e-hits');
        $table->column('n', Table::TYPE_INT);
        $table->column('f', Table::TYPE_FLOAT);
        $table->column('s', Table::TYPE_STRING, 32);
        $table->create();
    }
    return $table;
}

Server::create(static function (Request $request, Response $response) use ($boot, $bootPid): mixed {
    $pid = getmypid();
    return match ($request->path) {
        '/hit' => (static function () use ($response, $boot, $pid): Response {
            $total = named()->incr('total', 'n');
            named()->incr('pid-' . $pid, 'n');
            named()->incr('total', 'f', 0.5);
            $boot->incr('total', 'n');
            return $response->send((string) $total);
        })(),
        '/stats' => (static function () use ($response, $boot, $pid, $bootPid): Response {
            $pids = [];
            foreach (named() as $key => $row) {
                if (str_starts_with($key, 'pid-')) {
                    $pids[substr($key, 4)] = $row['n'];
                }
            }
            return $response->json([
                'total' => named()->get('total', 'n'),
                'float' => named()->get('total', 'f'),
                'boot' => $boot->get('total', 'n'),
                'pids' => $pids,
                'forked' => $pid !== $bootPid,
                'count' => named()->count(),
            ]);
        })(),
        '/basics' => (static function () use ($response): Response {
            $t = named();
            $t->set('row', ['n' => 7, 'f' => 2.5, 's' => 'seven']);
            $out = [$t->get('row'), $t->exists('row'), $t->del('row'), $t->exists('row'), $t->get('row')];
            return $response->json($out);
        })(),
        default => $response->status(404)->send('not found: ' . $request->path),
    };
})->listen($port);
