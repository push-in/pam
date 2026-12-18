<?php

declare(strict_types=1);

// Cluster with task workers or pools (#239): the boot, which runs once in the
// zygote before any worker exists, tries to bind the task pool's address the
// way another local program would (no SO_REUSEPORT). The master holds that
// port from its reservation on, so the bind must fail.

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;
use Pam\Shared\Tasks;

$taskAddress = getenv('PAM_TASK_ADDRESS');
$bootProbe = 'no task pool';
if (is_string($taskAddress) && $taskAddress !== '') {
    $socket = @stream_socket_server('tcp://' . $taskAddress, $code, $message);
    $bootProbe = $socket === false ? sprintf('refused: %s', $message) : 'bound';
    if ($socket !== false) {
        fclose($socket);
    }
}

Server::create(static function (Request $request, Response $response) use ($bootProbe): Response {
    if (Tasks::isTaskWorker()) {
        // a task is answered with its payload reversed; ticks get an empty body
        return $response->send(strrev($request->body()));
    }
    return match ($request->path) {
        '/probe' => $response->json([
            'boot' => $bootProbe,
            'tasks' => getenv('PAM_TASK_ADDRESS') ?: null,
            'listen' => getenv('PAM_INTERNAL_LISTEN_ADDRESS') ?: null,
            'pool' => getenv('PAM_WORKER_POOL') ?: null,
            'pid' => getmypid(),
        ]),
        '/task' => $response->send((string) (Tasks::resolve(['private-address'], 5000)[0] ?? 'pending')),
        default => $response->send('ok'),
    };
})->listen((int) (getenv('PAM_PORT') ?: 3000));
