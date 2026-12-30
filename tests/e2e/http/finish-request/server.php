<?php

declare(strict_types=1);

use Pam\Http\Response;
use Pam\Http\Server;

$port = (int) (getenv('PAM_PORT') ?: 3000);

// fastcgi_finish_request() in the native handler: the client gets what the
// request wrote, its header() and its status right away, and the handler runs
// on (Symfony's Response::send() before kernel.terminate). What the handler
// does afterwards is recorded here and read back through /log.
final class FinishLog
{
    /** @var list<string> */
    public static array $entries = [];
}

// fastcgi_finish_request() suspends the request's Fiber (a ResponseEnd
// operation) only when the server cannot send the response during the call:
// a started stream. A plain response goes out at once and the handler goes on
// in the same dispatch step. /suspends reads and resets the count.
final class ResponseEndSuspensions
{
    public static int $count = 0;
}
\Pam\Diagnostics\Channel::subscribe(static function (\Pam\Diagnostics\Event $event): void {
    if (
        $event->kind === \Pam\Diagnostics\EventKind::FiberSuspend
        && ($event->context['operationKind'] ?? null) === \Pam\Async\OperationKind::ResponseEnd->value
    ) {
        ResponseEndSuspensions::$count++;
    }
});

// The dispatch id of the request /hold keeps in flight.
final class HeldRequest
{
    public static string $id = '';
}

// Set while /cpu-then-finish runs after its fastcgi_finish_request(): the
// cleanup of a request the client reset must never run inside that call.
final class AfterFinish
{
    public static bool $running = false;
}

// Outside a request there is nothing to finish.
FinishLog::$entries[] = 'boot=' . var_export(fastcgi_finish_request(), true);

Server::createNative(static function (Response $response): ?Response {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $ms = (int) ($_GET['ms'] ?? 0);
    $tag = (string) ($_GET['tag'] ?? '');

    switch ($path) {
        case '/suspends':
            echo ResponseEndSuspensions::$count;
            ResponseEndSuspensions::$count = 0;
            return null;
        case '/log':
            echo implode("\n", FinishLog::$entries);
            FinishLog::$entries = [];
            return null;
        case '/basic':
            // header(), http_response_code() and echo, then work the client does not wait for.
            header('x-finish: yes');
            http_response_code(201);
            echo 'ok';
            $first = fastcgi_finish_request();
            $second = fastcgi_finish_request();
            echo 'dropped after finish';
            header('x-late: dropped');
            usleep($ms * 1000);
            FinishLog::$entries[] = "basic {$tag} first=" . var_export($first, true)
                . ' second=' . var_export($second, true);
            return null;
        case '/buffers':
            // Every buffer goes through its handler into the response, as FPM's php_output_end_all().
            ob_start();
            echo 'a';
            ob_start(static fn (string $buffer): string => strtoupper($buffer));
            echo 'b';
            fastcgi_finish_request();
            FinishLog::$entries[] = 'buffers level-after=' . ob_get_level();
            echo 'dropped';
            return null;
        case '/below-capture':
            // An application that ends every buffer first (Symfony's closeOutputBuffers()).
            echo 'one;';
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            echo 'two';
            fastcgi_finish_request();
            echo 'dropped';
            return null;
        case '/typed':
            // A printed body with the content type header() set.
            header('Content-Type: application/json');
            echo '{}';
            fastcgi_finish_request();
            return null;
        case '/response-object':
            // The transport's Response, like a handler that returns it.
            $response->json(['answer' => 42], 202)->header('x-object', '1');
            fastcgi_finish_request();
            $response->send('dropped');
            return $response;
        case '/after-wait':
            // Output from earlier dispatch steps (before a suspension) is part of the response.
            echo 'before;';
            \Pam\Async\delay(0.02);
            echo 'after';
            fastcgi_finish_request();
            \Pam\Async\delay($ms / 1000);
            FinishLog::$entries[] = "after-wait {$tag} resumed";
            return null;
        case '/stream':
            // A started stream ends with what is still buffered.
            $response->writeChunk('chunk;');
            echo 'tail';
            fastcgi_finish_request();
            $response->writeChunk('dropped');
            usleep($ms * 1000);
            FinishLog::$entries[] = "stream {$tag} done";
            return null;
        case '/flush-then-finish':
            // flush() started the stream; fastcgi_finish_request() sends the rest and its end.
            echo 'one;';
            flush();
            echo 'two';
            $finished = fastcgi_finish_request();
            echo 'dropped';
            flush();
            usleep($ms * 1000);
            FinishLog::$entries[] = "flush-then-finish {$tag} finished=" . var_export($finished, true);
            return null;
        case '/finish-then-flush':
            // flush() after the response ended does nothing and raises nothing.
            echo 'ok';
            fastcgi_finish_request();
            error_clear_last();
            flush();
            echo 'dropped';
            flush();
            FinishLog::$entries[] = "finish-then-flush {$tag} error=" . var_export(error_get_last(), true);
            return null;
        case '/body':
            // The body stays readable after the transport moved on to the next request.
            echo 'got ' . strlen((string) file_get_contents('php://input'));
            fastcgi_finish_request();
            usleep($ms * 1000);
            FinishLog::$entries[] = "body {$tag} " . sha1((string) file_get_contents('php://input'));
            return null;
        case '/upload':
            // Uploaded files live until the handler ends, as under FPM.
            $file = $_FILES['doc']['tmp_name'] ?? '';
            echo 'upload ' . (is_string($file) && is_file($file) ? filesize($file) : -1);
            fastcgi_finish_request();
            usleep($ms * 1000);
            FinishLog::$entries[] = "upload {$tag} "
                . (is_string($file) && is_file($file) ? sha1((string) file_get_contents($file)) : 'missing')
                . ' ' . (is_string($file) ? $file : '');
            return null;
        case '/hold':
            HeldRequest::$id = (string) \Pam\Async\FiberContext::get('pam.request_id');
            \Pam\Async\delay($ms / 1000);
            echo 'held';
            return null;
        case '/other-request':
            // PHP code that hands the server a response for a request other
            // than the one whose call runs (a callback an event loop resumes
            // in this call) sends nothing; ?own=1 is the control.
            $id = isset($_GET['own']) ? (string) \Pam\Async\FiberContext::get('pam.request_id') : HeldRequest::$id;
            $encode = (new \ReflectionMethod(\Pam\Internal\Runtime::class, 'encodeHttpResponse'))->getClosure();
            $sent = pam_native_response_end($id, $encode(['status' => 200, 'headers' => [], 'body' => 'injected']));
            echo 'sent=' . var_export($sent, true);
            return null;
        case '/parked':
            // Waits until the client resets the connection, which cancels it.
            try {
                \Pam\Async\delay(10);
                FinishLog::$entries[] = "parked {$tag} resumed";
            } catch (\Throwable $e) {
                FinishLog::$entries[] = "parked {$tag} cancelled inside-finish="
                    . var_export(AfterFinish::$running, true);
                throw $e;
            }
            return null;
        case '/cpu-then-finish':
            // Busy before the response, so the reset arrives before PHP writes it.
            ini_set('precision', '7');
            $until = microtime(true) + $ms / 1000;
            while (microtime(true) < $until) {
            }
            echo 'late';
            AfterFinish::$running = true;
            fastcgi_finish_request();
            usleep(100000);
            FinishLog::$entries[] = "cpu-then-finish {$tag} uri=" . ($_SERVER['REQUEST_URI'] ?? 'none')
                . ' tag=' . ($_GET['tag'] ?? 'none') . ' precision=' . ini_get('precision');
            AfterFinish::$running = false;
            return null;
        case '/throw-after':
            echo 'answered';
            fastcgi_finish_request();
            throw new \RuntimeException('failed after the response');
        case '/flush-finish-throw':
            // A stream that fastcgi_finish_request() completed is not cut by a
            // later exception: only a stream still open is aborted.
            echo 'one;';
            flush();
            echo 'two';
            fastcgi_finish_request();
            throw new \RuntimeException('failed after the streamed response');
        default:
            http_response_code(404);
            echo 'not found';
            return null;
    }
})->listen($port);
