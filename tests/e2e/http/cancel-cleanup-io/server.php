<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);
$started = ['/slow' => 0, '/plain' => 0, '/stubborn' => 0, '/stubborn-finally' => 0];
$cleanups = 0;
$swallowed = 0;
$closed = 0;
/** @var list<WeakReference<Fiber>> $dropped the Fibers of the requests that swallow every cancellation */
$dropped = [];

Server::create(static function (Request $request, Response $response) use (&$started, &$cleanups, &$swallowed, &$closed, &$dropped): Response {
    if (isset($started[$request->path])) {
        $started[$request->path]++;
    }
    if ($request->path === '/slow') {
        // The client leaves while this waits. The cleanup then waits on a socket again,
        // as a lock release, a session write or a rollback does: it connects to the test's
        // listener, which never answers.
        try {
            \Pam\Async\delay(5.0);
        } finally {
            $cleanups++;
            $stream = \Pam\Async\connect('127.0.0.1:' . (int) $request->getQuery('hold', '0'), 2.0);
            \Pam\Async\write($stream, "release\n", 2.0);
            \Pam\Async\read($stream, 1);
        }
        return $response->send('done');
    }
    if ($request->path === '/plain') {
        // Control: nothing to clean up.
        \Pam\Async\delay(5.0);
        return $response->send('done');
    }
    if ($request->path === '/stubborn') {
        // Code that catches the cancellation and waits again, every time: the runtime
        // gives up after a bounded number of cancellations and drops the request.
        $dropped[] = WeakReference::create(\Fiber::getCurrent());
        while (true) {
            try {
                \Pam\Async\delay(5.0);
            } catch (\Pam\Http\RequestCancelled) {
                $swallowed++;
            }
        }
    }
    if ($request->path === '/stubborn-finally') {
        // The same, with a finally that only runs when PHP force-closes the dropped Fiber:
        // it prints, waits (which throws in a closing Fiber) and throws.
        $dropped[] = WeakReference::create(\Fiber::getCurrent());
        try {
            while (true) {
                try {
                    \Pam\Async\delay(5.0);
                } catch (\Pam\Http\RequestCancelled) {
                    $swallowed++;
                }
            }
        } finally {
            $closed++;
            echo 'printed while closing';
            try {
                \Pam\Async\delay(5.0);
            } catch (\FiberError) {
            }
            throw new \RuntimeException('thrown while closing');
        }
    }
    if ($request->path === '/pending') {
        $metrics = json_decode(\Pam\Internal\Runtime::runtimeMetrics(), true, flags: JSON_THROW_ON_ERROR);
        return $response->json([
            // This request is one of them.
            'httpDispatches' => is_array($metrics) ? ($metrics['httpDispatches'] ?? -1) : -1,
            'openFds' => count(scandir('/dev/fd') ?: []) - 2,
            'started' => $started,
            'cleanups' => $cleanups,
            'swallowed' => $swallowed,
            'closed' => $closed,
            // Dropped requests whose Fiber (and its stack) is still allocated.
            'droppedAlive' => count(array_filter($dropped, static fn (WeakReference $fiber): bool => $fiber->get() !== null)),
        ]);
    }
    return $response->status(404)->send('not found');
})->listen($port);
