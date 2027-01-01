<?php

declare(strict_types=1);

namespace Pam\Laravel {
    use Illuminate\Contracts\Foundation\Application as ApplicationContract;
    use Illuminate\Contracts\Http\Kernel as KernelContract;
    use Illuminate\Foundation\Application as LaravelApplication;
    use Illuminate\Http\Request as LaravelRequest;
    use Illuminate\Http\UploadedFile as LaravelUploadedFile;
    use Pam\Http\Request;
    use Pam\Http\Response;
    use Pam\Http\Server;
    use Symfony\Component\HttpFoundation\BinaryFileResponse;
    use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
    use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
    use Symfony\Component\HttpFoundation\StreamedResponse;

    /**
     * Persistent Laravel host compiled into Pam.
     *
     * The framework is booted once. Every request receives a shallow application
     * sandbox, matching Laravel's long-running worker model without requiring a
     * server-specific Composer package.
     */
    final class Application
    {
        private const DEFAULT_MAX_RESPONSE_BYTES = 256 * 1024 * 1024;
        private const DEFAULT_MAX_RESPONSE_CHUNK_BYTES = 1024 * 1024;

        private function __construct(
            private readonly LaravelApplication $application,
        ) {
        }

        public static function boot(string $basePath): self
        {
            if (!class_exists(LaravelApplication::class)) {
                throw new \LogicException(
                    'Laravel is not installed. Run `pam composer install` in the project first.',
                );
            }

            $bootstrap = rtrim($basePath, DIRECTORY_SEPARATOR) . '/bootstrap/app.php';
            if (!is_file($bootstrap)) {
                throw new \RuntimeException("Laravel bootstrap file not found: {$bootstrap}");
            }

            $application = require $bootstrap;
            if (!$application instanceof LaravelApplication) {
                throw new \UnexpectedValueException(
                    'bootstrap/app.php must return an Illuminate\\Foundation\\Application.',
                );
            }

            $storagePath = getenv('PAM_LARAVEL_STORAGE_PATH');
            if (is_string($storagePath) && $storagePath !== '') {
                if (!is_dir($storagePath) || !is_writable($storagePath)) {
                    throw new \RuntimeException(
                        "PAM_LARAVEL_STORAGE_PATH must be a writable directory: {$storagePath}",
                    );
                }
                $application->useStoragePath($storagePath);
                self::prepareStoragePath($storagePath);
            }

            // Laravel's normal HTTP kernel binds the incoming request before it
            // boots providers. A persistent host boots once, before the first
            // network request, so packages such as Telescope still require a
            // valid bootstrap request during their service-provider lifecycle.
            $bootstrapRequest = LaravelRequest::create('http://127.0.0.1/', 'GET');
            $application->instance('request', $bootstrapRequest);
            $kernel = Sandbox::kernel($application);
            $kernel->bootstrap();
            Sandbox::warmPersistentServices($application);
            $application->forgetInstance('request');
            \Illuminate\Support\Facades\Request::clearResolvedInstance('request');
            unset($bootstrapRequest);
            Sandbox::rememberBootState($application);

            return new self($application);
        }

        private static function prepareStoragePath(string $storagePath): void
        {
            foreach ([
                'app/private',
                'app/public',
                'framework/cache/data',
                'framework/sessions',
                'framework/testing',
                'framework/views',
                'logs',
            ] as $relativePath) {
                $directory = $storagePath . DIRECTORY_SEPARATOR . $relativePath;
                if (
                    !is_dir($directory)
                    && !mkdir($directory, 0775, true)
                    && !is_dir($directory)
                ) {
                    throw new \RuntimeException(
                        "Unable to create Laravel storage directory: {$directory}",
                    );
                }
            }
        }

        public static function create(string $basePath): self
        {
            return self::boot($basePath);
        }

        /** @param array<string, mixed> $options */
        public function listen(
            int $port = 3000,
            string $host = '127.0.0.1',
            array $options = [],
        ): void {
            $concurrency = $options['maxConcurrentRequests'] ?? 1;
            if ($concurrency !== 1) {
                $message = 'Laravel requires maxConcurrentRequests=1 per worker because framework managers '
                    . 'are process-global. Scale safely with `pam start --workers N`.';
                fwrite(\STDERR, "pam: {$message}\n");
                throw new \LogicException($message);
            }
            $options['maxConcurrentRequests'] = 1;
            $options['maxResponseBytes'] ??= self::DEFAULT_MAX_RESPONSE_BYTES;
            $maxResponseBytes = $options['maxResponseBytes'];
            $options['maxResponseChunkBytes'] ??= is_int($maxResponseBytes)
                ? min(self::DEFAULT_MAX_RESPONSE_CHUNK_BYTES, $maxResponseBytes)
                : self::DEFAULT_MAX_RESPONSE_CHUNK_BYTES;
            Server::create($this->handle(...))->listen($port, $host, $options);
        }

        public function handle(Request $request, Response $response): Response
        {
            $sandbox = clone $this->application;
            $laravelRequest = RequestFactory::fromPam($request);
            $laravelResponse = null;
            $outputLevel = ob_get_level();
            ob_start();

            try {
                Sandbox::activate($this->application, $sandbox, $laravelRequest);
                $kernel = Sandbox::kernel($sandbox);

                $laravelResponse = $kernel->handle($laravelRequest);
                $capturedOutput = (string) ob_get_clean();
                try {
                    return ResponseFactory::toPam(
                        $laravelRequest,
                        $laravelResponse,
                        $response,
                        $capturedOutput,
                    );
                } finally {
                    // Stream callbacks run while toPam() is suspended on native
                    // backpressure. Termination must happen after the stream has
                    // completed (or been cancelled), just like Laravel's normal
                    // HTTP kernel lifecycle.
                    $kernel->terminate($laravelRequest, $laravelResponse);
                }
            } finally {
                while (ob_get_level() > $outputLevel) {
                    ob_end_clean();
                }
                Sandbox::release(
                    $this->application,
                    $sandbox,
                    $laravelRequest,
                );
                unset($laravelRequest, $laravelResponse, $sandbox);
            }
        }

        public function laravel(): ApplicationContract
        {
            return $this->application;
        }
    }

    /** @internal Builds the Laravel request of {@see Application}. */
    final class RequestFactory
    {
        public static function fromPam(Request $request): LaravelRequest
        {
            $base = new SymfonyRequest(
                query: $request->query(),
                request: $_POST,
                attributes: [],
                cookies: $_COOKIE,
                files: self::normalizeUploadedFiles($_FILES),
                server: $_SERVER,
                content: $request->body(),
            );

            $laravelRequest = LaravelRequest::createFromBase($base);
            // Without a Host header (an HTTP/1.0 health check), Symfony takes
            // the port from SERVER_PORT, which the PAM server does not set
            // (Octane's EnsureRequestServerPortMatchesScheme).
            $port = $laravelRequest->getPort();
            if ($port === null || $port === '') {
                $laravelRequest->server->set('SERVER_PORT', $laravelRequest->getScheme() === 'https' ? 443 : 80);
            }

            return $laravelRequest;
        }

        /**
         * Pam parses multipart bodies itself and owns the temporary files. Mark
         * those files as trusted test-mode uploads so Symfony does not call
         * is_uploaded_file(), which only recognizes uploads created by a web
         * SAPI. The same conversion preserves PHP's nested multi-file shape.
         *
         * @param array<string|int, mixed> $files
         * @return array<string|int, mixed>
         */
        private static function normalizeUploadedFiles(array $files): array
        {
            $normalized = [];
            foreach ($files as $name => $file) {
                if (
                    is_array($file)
                    && array_key_exists('tmp_name', $file)
                    && array_key_exists('error', $file)
                ) {
                    $normalized[$name] = self::normalizePhpUpload($file);
                } elseif (is_array($file)) {
                    $normalized[$name] = self::normalizeUploadedFiles($file);
                } else {
                    $normalized[$name] = $file;
                }
            }

            return $normalized;
        }

        /**
         * @param array<string, mixed> $file
         * @return LaravelUploadedFile|array<array-key, mixed>|null
         */
        private static function normalizePhpUpload(array $file): LaravelUploadedFile|array|null
        {
            $temporary = $file['tmp_name'] ?? '';
            if (is_array($temporary)) {
                $uploads = [];
                foreach (array_keys($temporary) as $key) {
                    $child = [];
                    foreach (['name', 'full_path', 'type', 'tmp_name', 'error', 'size'] as $field) {
                        $values = $file[$field] ?? null;
                        $child[$field] = is_array($values) ? ($values[$key] ?? null) : $values;
                    }
                    $uploads[$key] = self::normalizePhpUpload($child);
                }

                return $uploads;
            }

            $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
            if (!is_int($error)) {
                throw new \UnexpectedValueException('Upload error must be an integer.');
            }
            if ($error === UPLOAD_ERR_NO_FILE) {
                return null;
            }

            $original = $file['full_path'] ?? $file['name'] ?? '';
            if (!is_string($temporary) || !is_string($original)) {
                throw new \UnexpectedValueException('Upload paths must be strings.');
            }
            return new LaravelUploadedFile(
                path: $temporary,
                originalName: $original,
                mimeType: is_string($file['type'] ?? null) ? $file['type'] : null,
                error: $error,
                test: true,
            );
        }
    }

    /** @internal Sends the Laravel response of {@see Application}. */
    final class ResponseFactory
    {
        private const OUTPUT_CHUNK_BYTES = 64 * 1024;
        public static function isStreaming(): bool
        {
            return Response::isStreamingOutput();
        }

        public static function toPam(
            LaravelRequest $request,
            SymfonyResponse $source,
            Response $target,
            string $capturedOutput = '',
        ): Response {
            $source->prepare($request);
            $target->status($source->getStatusCode());

            foreach ($source->headers->allPreserveCaseWithoutCookies() as $name => $values) {
                // PHP stores a numeric name ("123", a valid token) as an int key.
                $name = (string) $name;
                $normalized = strtolower($name);
                if (in_array($normalized, ['connection', 'transfer-encoding'], true)) {
                    continue;
                }
                if ($normalized === 'content-length' && $capturedOutput !== '') {
                    continue;
                }
                foreach ($values as $value) {
                    $target->addHeader($name, $value);
                }
            }
            foreach ($source->headers->getCookies() as $cookie) {
                $target->addHeader('set-cookie', (string) $cookie);
            }

            if ($request->isMethod('HEAD') || in_array($source->getStatusCode(), [204, 304], true)) {
                return $target->send('');
            }

            if ($source instanceof StreamedResponse || $source instanceof BinaryFileResponse) {
                $contentType = $source->headers->get('content-type');
                if (!is_string($contentType) || $contentType === '') {
                    $contentType = 'application/octet-stream';
                }
                $target->header('content-type', $contentType);
                self::streamContent($source, $target, $capturedOutput);

                return $target;
            }

            $content = $source->getContent();
            return $target->send($capturedOutput . ($content === false ? '' : $content));
        }

        private static function streamContent(
            StreamedResponse|BinaryFileResponse $response,
            Response $target,
            string $capturedOutput,
        ): void {
            if ($capturedOutput !== '') {
                $target->writeChunk($capturedOutput);
            }

            $target->streamOutput(
                static function () use ($response): void {
                    $response->sendContent();
                },
                self::OUTPUT_CHUNK_BYTES,
            );
        }

    }

    /** @internal The per-request container sandbox of {@see Application}. */
    final class Sandbox
    {
        /**
         * Resolve Laravel's stateful managers in the root container before the
         * request sandbox is cloned. Lazy singletons first resolved inside a
         * disposable sandbox would otherwise lose database connections, array
         * cache entries, filesystem adapters, queues, and session handlers at
         * the end of that request.
         *
         * Services that a shared object keeps are warmed too, as Octane does.
         * Otherwise the object kept the copy of the request that created it,
         * and every later request made its own: the cookie session handler
         * queued every later session on a jar no response sent, and a database
         * connection reported its transactions to a manager that later
         * requests' after-commit events and jobs did not wait on, so they ran
         * before the commit, even on a rollback. The cookie queue is emptied
         * after every request.
         */
        public static function warmPersistentServices(LaravelApplication $application): void
        {
            foreach ([
                'auth',
                'cache',
                'cookie',
                'db',
                'db.transactions',
                'filesystem',
                'mail.manager',
                'queue',
                'session',
            ] as $binding) {
                if ($application->bound($binding) && !$application->resolved($binding)) {
                    $application->make($binding);
                }
            }
        }

        public static function kernel(LaravelApplication $application): KernelContract
        {
            $kernel = self::resolvedObject($application, KernelContract::class);
            if (!$kernel instanceof KernelContract) {
                throw new \UnexpectedValueException('Laravel HTTP kernel could not be resolved.');
            }

            return $kernel;
        }

        public static function activate(
            LaravelApplication $root,
            LaravelApplication $sandbox,
            LaravelRequest $request,
        ): void {
            // The clone still bound `app` (the App facade, app('app') and an
            // injected Application or Container are aliases of it) and the
            // Container class to the root that every request is cloned from,
            // so what one request set through them reached every later one
            // (Octane's CurrentApplication::set()).
            $sandbox->instance('app', $sandbox);
            $sandbox->instance(\Illuminate\Container\Container::class, $sandbox);
            \Illuminate\Container\Container::setInstance($sandbox);
            \Illuminate\Support\Facades\Facade::setFacadeApplication($sandbox);
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
            // A guard resolved on the root keeps the user it authenticated
            // (Octane's FlushAuthenticationState).
            $sandbox->forgetInstance('auth.driver');

            if ($sandbox->resolved('config')) {
                $sandbox->instance('config', clone self::resolvedObject($sandbox, 'config'));
            }
            if ($sandbox->resolved('url')) {
                $sandbox->instance('url', clone self::resolvedObject($sandbox, 'url'));
            }
            if ($sandbox->resolved('events')) {
                $events = self::resolvedObject($sandbox, 'events');
                if ($events instanceof \Illuminate\Events\Dispatcher) {
                    $events = clone $events;
                    self::replaceProperty($events, 'container', $sandbox);
                    $sandbox->instance('events', $events);
                }
            }
            if ($sandbox->resolved('translator')) {
                $translator = self::resolvedObject($sandbox, 'translator');
                if ($translator instanceof \Illuminate\Translation\Translator) {
                    $translator = clone $translator;
                    self::useConfiguredLocale($sandbox, $translator);
                    $sandbox->instance('translator', $translator);
                }
            }
            if ($sandbox->resolved('validator')) {
                $validator = self::resolvedObject($sandbox, 'validator');
                if ($validator instanceof \Illuminate\Validation\Factory) {
                    $validator = clone $validator;
                    if ($sandbox->resolved('translator')) {
                        self::replaceProperty(
                            $validator,
                            'translator',
                            self::resolvedObject($sandbox, 'translator'),
                        );
                    }
                    $sandbox->instance('validator', $validator);
                }
            }
            if ($sandbox->resolved(\Illuminate\Bus\Dispatcher::class)) {
                $bus = clone self::resolvedObject(
                    $sandbox,
                    \Illuminate\Bus\Dispatcher::class,
                );
                self::replaceProperty($bus, 'container', $sandbox);
                self::replaceProperty(
                    $bus,
                    'pipeline',
                    new \Illuminate\Pipeline\Pipeline($sandbox),
                );
                $sandbox->instance(\Illuminate\Bus\Dispatcher::class, $bus);
                $sandbox->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $bus);
                $sandbox->instance(\Illuminate\Contracts\Bus\QueueingDispatcher::class, $bus);
            }
            // Inertia keeps a request's shared props, root view, version and
            // SSR exclusions on singletons the boot may have made, and the
            // next request of the worker answered with them, whoever sent it.
            self::resetBootState($root, $sandbox);

            $root->instance('request', $request);
            $sandbox->instance('request', $request);
            self::pointServicesAt($sandbox);
            // release() forgets them after every request; this covers a
            // request whose release() never ran (Octane flushes them when a
            // request arrives).
            self::forgetIdentity($sandbox);

            if (class_exists(\Illuminate\Pagination\PaginationState::class)) {
                \Illuminate\Pagination\PaginationState::resolveUsing($sandbox);
            }
            self::pointCarbonAt($root, $sandbox);
        }

        public static function release(
            LaravelApplication $root,
            LaravelApplication $sandbox,
            LaravelRequest $request,
        ): void {
            try {
                try {
                    self::rollBackOpenTransactions($root, $sandbox);

                    $route = self::requestRoute($request);
                    if ($route instanceof \Illuminate\Routing\Route) {
                        $route->flushController();
                    }
                } finally {
                    // The next client must never get this request's login,
                    // session or cookies, whatever the cleanup above did.
                    self::clearRequestState($sandbox);
                }
            } finally {
                self::pointServicesAt($root);
                self::clearRootState($root);
                self::resetBootState($root);
                $sandbox->flush();
                \Illuminate\Container\Container::setInstance($root);
                \Illuminate\Support\Facades\Facade::setFacadeApplication($root);
                \Illuminate\Support\Facades\Facade::clearResolvedInstances();
                self::pointCarbonAt($root, null);
            }
        }

        /**
         * Roll back the transactions a request left open, as pam-laravel's
         * StateGuard does. A request that returns before its commit, or fails
         * after beginTransaction(), leaves one open on a connection every
         * request shares: the next requests, from any client, ran inside it,
         * read its uncommitted writes, and committed only savepoints, lost
         * when the worker stopped. The warning names no SQL and no value.
         *
         * A rollback can fail: the connection was lost, or an after-rollback
         * callback threw. Nothing of that may stop the cleanup that follows.
         * The connection is closed, so the next request connects again at
         * level 0; its transaction manager is detached first, because
         * Laravel 13's disconnect() runs the rollback callbacks again. It
         * stays the same object in the manager: services made before (the
         * database queue, the database session handler) hold it, and a purged
         * one stayed with them, with the failed request's event dispatcher
         * and a database session of its own, outside every later transaction.
         * A new manager then replaces the one every connection shares, which
         * still holds the abandoned transaction: its after-commit callbacks
         * would run on the next commit. Only then does the failure go to the
         * application's exception handler, which may itself use the database.
         */
        private static function rollBackOpenTransactions(
            LaravelApplication $root,
            LaravelApplication $sandbox,
        ): void {
            if (!$sandbox->resolved('db')) {
                return;
            }
            $database = self::resolvedObject($sandbox, 'db');
            if (!$database instanceof \Illuminate\Database\DatabaseManager) {
                return;
            }
            $failures = [];
            foreach ($database->getConnections() as $name => $connection) {
                $levels = $connection->transactionLevel();
                if ($levels < 1) {
                    continue;
                }
                $failure = '';
                try {
                    $connection->rollBack(0);
                } catch (\Throwable $error) {
                    $connection->unsetTransactionManager();
                    try {
                        $connection->disconnect();
                    } catch (\Throwable) {
                        // Without its manager, disconnect() only drops the PDO
                        // handles.
                    }
                    $failures[] = $error;
                    $failure = sprintf('; the rollback failed (%s), so the connection was closed', $error::class);
                }
                error_log(sprintf(
                    'pam laravel: rolled back %d open transaction level(s) left by a request on connection %s%s',
                    $levels,
                    $name,
                    $failure,
                ));
            }
            if ($failures === []) {
                return;
            }
            if ($sandbox->bound('db.transactions')) {
                $transactions = new \Illuminate\Database\DatabaseTransactionsManager();
                $root->instance('db.transactions', $transactions);
                $sandbox->instance('db.transactions', $transactions);
                foreach ($database->getConnections() as $connection) {
                    $connection->setTransactionManager($transactions);
                }
            }
            foreach ($failures as $error) {
                self::report($sandbox, $error);
            }
        }

        /**
         * A failure in the cleanup after a request goes to the application's
         * exception handler, as one inside the request would.
         */
        private static function report(LaravelApplication $application, \Throwable $error): void
        {
            try {
                if ($application->bound(\Illuminate\Contracts\Debug\ExceptionHandler::class)) {
                    $handler = $application->make(\Illuminate\Contracts\Debug\ExceptionHandler::class);
                    if ($handler instanceof \Illuminate\Contracts\Debug\ExceptionHandler) {
                        $handler->report($error);
                    }
                }
            } catch (\Throwable) {
                // The warning on standard error still names the failure.
            }
        }

        /**
         * What a request may still have left on the root application or on
         * services every request shares (Octane's Worker::handle() and its
         * FlushTemporaryContainerInstances listener).
         */
        private static function clearRootState(LaravelApplication $root): void
        {
            $root->forgetInstance('request');
            $root->forgetInstance('auth.driver');
            if (method_exists($root, 'resetScope')) {
                $root->resetScope();
            }
            $root->forgetScopedInstances();

            if ($root->resolved('router')) {
                self::replaceProperty(self::resolvedObject($root, 'router'), 'currentRequest', null);
            }

            // The Blade engine registers its compiled-view cache reset on the
            // application that first resolves it: the first request's sandbox.
            // Resolved again for every request, it is reset after each one, so
            // an edited view recompiles.
            if ($root->resolved('view.engine.resolver')) {
                $engines = self::resolvedObject($root, 'view.engine.resolver');
                if ($engines instanceof \Illuminate\View\Engines\EngineResolver) {
                    $engines->forget('blade');
                    $engines->forget('php');
                }
            }
        }

        /**
         * Every request starts in the configured locale, whatever a request
         * left the root's translator with (Octane's FlushLocaleState).
         */
        private static function useConfiguredLocale(
            LaravelApplication $sandbox,
            \Illuminate\Translation\Translator $translator,
        ): void {
            if (!$sandbox->resolved('config')) {
                return;
            }
            $config = self::resolvedObject($sandbox, 'config');
            if (!$config instanceof \Illuminate\Contracts\Config\Repository) {
                return;
            }
            $locale = $config->get('app.locale');
            if (is_string($locale) && $locale !== '') {
                $translator->setLocale($locale);
            }
            $fallback = $config->get('app.fallback_locale');
            if (is_string($fallback) && $fallback !== '') {
                $translator->setFallback($fallback);
            }
        }

        /**
         * Carbon's locale is process-wide: every request starts from the
         * root's locale, and Carbon's Laravel provider, which follows
         * App::setLocale(), reads the locale of the request's sandbox while it
         * runs and of the root between requests (Octane's FlushLocaleState).
         */
        private static function pointCarbonAt(LaravelApplication $root, ?LaravelApplication $sandbox): void
        {
            if (!class_exists(\Carbon\Laravel\ServiceProvider::class)) {
                return;
            }
            foreach ($root->getProviders(\Carbon\Laravel\ServiceProvider::class) as $provider) {
                if ($provider instanceof \Carbon\Laravel\ServiceProvider) {
                    $provider->setAppGetter($sandbox === null ? null : static fn (): LaravelApplication => $sandbox);
                }
            }
            (new \Carbon\Laravel\ServiceProvider($root))->updateLocale();
        }

        private static function pointServicesAt(LaravelApplication $application): void
        {
            $kernel = self::kernel($application);
            if (method_exists($kernel, 'setApplication')) {
                $kernel->setApplication($application);
            }

            self::callIfResolved($application, 'router', 'setContainer', $application);
            self::callIfResolved($application, 'view', 'setContainer', $application);
            self::callIfResolved($application, 'validator', 'setContainer', $application);
            self::callIfResolved($application, 'filesystem', 'setApplication', $application);
            self::callIfResolved($application, 'cache', 'setApplication', $application);
            self::callIfResolved($application, 'db', 'setApplication', $application);
            self::callIfResolved($application, 'log', 'setApplication', $application);
            self::callIfResolved($application, 'mail.manager', 'setApplication', $application);
            self::callIfResolved($application, 'queue', 'setApplication', $application);
            self::callIfResolved($application, 'auth', 'setApplication', $application);
            self::callIfResolved($application, 'session', 'setContainer', $application);
            self::callIfResolved($application, 'hash', 'setContainer', $application);
            foreach ([
                \Illuminate\Broadcasting\BroadcastManager::class => 'setApplication',
                \Illuminate\Notifications\ChannelManager::class => 'setContainer',
                \Illuminate\Contracts\Auth\Access\Gate::class => 'setContainer',
                \Illuminate\Contracts\Pipeline\Hub::class => 'setContainer',
                'Laravel\\Socialite\\Contracts\\Factory' => 'setContainer',
            ] as $binding => $method) {
                self::callIfResolved($application, $binding, $method, $application);
            }

            // The database session handler resolves the authenticated user
            // through the container it was created with: the first request's
            // sandbox, flushed since.
            if ($application->resolved('session')) {
                $sessions = self::resolvedObject($application, 'session');
                if (method_exists($sessions, 'getDrivers')) {
                    foreach ($sessions->getDrivers() as $session) {
                        $handler = is_object($session) && method_exists($session, 'getHandler')
                            ? $session->getHandler()
                            : null;
                        if ($handler instanceof \Illuminate\Session\DatabaseSessionHandler) {
                            $handler->setContainer($application);
                        }
                    }
                }
            }

            $events = $application->resolved('events')
                ? self::resolvedObject($application, 'events')
                : null;
            if ($events instanceof \Illuminate\Contracts\Events\Dispatcher) {
                if ($events instanceof \Illuminate\Events\Dispatcher) {
                    self::replaceProperty($events, 'container', $application);
                } elseif (method_exists($events, 'setContainer')) {
                    $events->setContainer($application);
                }
                \Illuminate\Database\Eloquent\Model::setEventDispatcher($events);
                // Connections opened earlier keep the dispatcher they were
                // given. Each request's queries go to its own, and between
                // requests to the root's: a query listener a request
                // registered never hears the next request's SQL and bindings.
                if ($application->resolved('db')) {
                    $database = self::resolvedObject($application, 'db');
                    if ($database instanceof \Illuminate\Database\DatabaseManager) {
                        foreach ($database->getConnections() as $connection) {
                            $connection->setEventDispatcher($events);
                        }
                    }
                }
                // Cache repositories keep the dispatcher of the application
                // that made them: the first request's sandbox. From the second
                // request of a worker on, a cache listener a request registered
                // heard none of its CacheHit, CacheMissed or KeyWritten events.
                // A store configured without events ('events' => false) keeps
                // none.
                if ($application->resolved('cache')) {
                    $cache = self::resolvedObject($application, 'cache');
                    $stores = $cache instanceof \Illuminate\Cache\CacheManager
                        ? self::propertyValue($cache, 'stores')
                        : [];
                    foreach (is_array($stores) ? $stores : [] as $repository) {
                        if (
                            $repository instanceof \Illuminate\Cache\Repository
                            && $repository->getEventDispatcher() !== null
                        ) {
                            $repository->setEventDispatcher($events);
                        }
                    }
                }
            }

            if ($application->resolved('validator')) {
                $validator = self::resolvedObject($application, 'validator');
                if (
                    $validator instanceof \Illuminate\Validation\Factory
                    && $application->resolved('translator')
                ) {
                    self::replaceProperty(
                        $validator,
                        'translator',
                        self::resolvedObject($application, 'translator'),
                    );
                }
            }

            if ($application->resolved(\Illuminate\Bus\Dispatcher::class)) {
                $bus = self::resolvedObject($application, \Illuminate\Bus\Dispatcher::class);
                self::replaceProperty($bus, 'container', $application);
                self::replaceProperty(
                    $bus,
                    'pipeline',
                    new \Illuminate\Pipeline\Pipeline($application),
                );
            }

            if ($application->resolved('view')) {
                $view = self::resolvedObject($application, 'view');
                if (method_exists($view, 'share')) {
                    $view->share('app', $application);
                }
                if ($events instanceof \Illuminate\Contracts\Events\Dispatcher) {
                    self::replaceProperty($view, 'events', $events);
                }
            }

            if (
                $application->resolved('router')
                && $events instanceof \Illuminate\Contracts\Events\Dispatcher
            ) {
                self::replaceProperty(
                    self::resolvedObject($application, 'router'),
                    'events',
                    $events,
                );
            }

            if ($application->resolved('routes')) {
                $routes = self::resolvedObject($application, 'routes');
                if (method_exists($routes, 'setContainer')) {
                    $routes->setContainer($application);
                }
                // Iterating a cached (compiled) collection builds a new Route
                // for every route, twice per request; it hands matched routes
                // its own container, so only the routes it keeps by name need
                // it (Octane's GiveNewApplicationInstanceToRouter).
                $kept = $routes instanceof \Illuminate\Routing\CompiledRouteCollection
                    ? self::propertyValue($routes, 'nameCache')
                    : $routes;
                if (is_iterable($kept)) {
                    foreach ($kept as $route) {
                        if (is_object($route) && method_exists($route, 'setContainer')) {
                            $route->setContainer($application);
                        }
                    }
                }
            }
        }

        /**
         * What identifies a request's visitor on services every request
         * shares: the user each auth guard holds, the session store's
         * attributes and id, and the cookies queued on the jar (Octane's
         * FlushAuthenticationState, FlushSessionState and FlushQueuedCookies).
         */
        private static function forgetIdentity(LaravelApplication $application): void
        {
            if ($application->resolved('cookie')) {
                $cookies = self::resolvedObject($application, 'cookie');
                if (method_exists($cookies, 'flushQueuedCookies')) {
                    $cookies->flushQueuedCookies();
                }
            }

            if ($application->resolved('auth')) {
                $auth = self::resolvedObject($application, 'auth');
                if (method_exists($auth, 'forgetGuards')) {
                    $auth->forgetGuards();
                }
            }

            if ($application->resolved('session')) {
                $sessions = self::resolvedObject($application, 'session');
                if (method_exists($sessions, 'getDrivers')) {
                    foreach ($sessions->getDrivers() as $session) {
                        if (is_object($session) && method_exists($session, 'flush')) {
                            // StartSession has already persisted the attributes.
                            // Clear only the reusable Store object so a request
                            // without a cookie cannot inherit the prior session,
                            // nor its id.
                            $session->flush();
                            if (method_exists($session, 'regenerate')) {
                                $session->regenerate();
                            }
                        }
                    }
                }
            }
        }

        private static function clearRequestState(LaravelApplication $application): void
        {
            if ($application->resolved('view')) {
                $view = self::resolvedObject($application, 'view');
                if (method_exists($view, 'flushState')) {
                    $view->flushState();
                }
            }

            self::forgetIdentity($application);

            if ($application->resolved('db')) {
                $database = self::resolvedObject($application, 'db');
                if (method_exists($database, 'getConnections')) {
                    foreach ($database->getConnections() as $connection) {
                        if (!is_object($connection)) {
                            continue;
                        }
                        foreach ([
                            'flushQueryLog',
                            'forgetRecordModificationState',
                            'resetTotalQueryDuration',
                            'allowQueryDurationHandlersToRunAgain',
                        ] as $method) {
                            if (method_exists($connection, $method)) {
                                $connection->{$method}();
                            }
                        }
                    }
                }
            }

            if ($application->resolved('log')) {
                $log = self::resolvedObject($application, 'log');
                foreach (['flushSharedContext', 'withoutContext'] as $method) {
                    if (method_exists($log, $method)) {
                        $log->{$method}();
                    }
                }
                // Buffering and fingers-crossed handlers would carry this
                // request's records into the next (Octane's FlushMonologState).
                if (method_exists($log, 'getChannels')) {
                    foreach ($log->getChannels() as $channel) {
                        $logger = is_object($channel) && method_exists($channel, 'getLogger')
                            ? $channel->getLogger()
                            : null;
                        if ($logger instanceof \Monolog\ResettableInterface) {
                            $logger->reset();
                        }
                    }
                }
            }

            // Services and packages that keep a request's state on a service
            // every request shares (Octane's prepareApplicationForNextOperation()
            // listeners): mailers and notification channels made with an old
            // sandbox, Vite's preloaded assets, Livewire's per-request flags,
            // and the Scout and Socialite drivers made for an old request.
            foreach ([
                'mail.manager' => 'forgetMailers',
                \Illuminate\Notifications\ChannelManager::class => 'forgetDrivers',
                \Illuminate\Foundation\Vite::class => 'flush',
                'Livewire\\LivewireManager' => 'flushState',
                'Laravel\\Scout\\EngineManager' => 'forgetEngines',
                'Laravel\\Socialite\\Contracts\\Factory' => 'forgetDrivers',
            ] as $binding => $method) {
                if ($application->resolved($binding)) {
                    $service = self::resolvedObject($application, $binding);
                    if (method_exists($service, $method)) {
                        $service->{$method}();
                    }
                }
            }

            foreach ([
                \Illuminate\Support\Once::class => 'flush',
                \Illuminate\Support\Str::class => 'flushCache',
                \Illuminate\Validation\Validator::class => 'flushState',
                \Illuminate\Foundation\Http\FormRequest::class => 'flushState',
                \Illuminate\Http\Client\Response::class => 'flushState',
                \Illuminate\Http\Resources\Json\JsonResource::class => 'flushState',
            ] as $class => $method) {
                if (class_exists($class) && method_exists($class, $method)) {
                    $class::{$method}();
                }
            }

            if (method_exists($application, 'resetScope')) {
                $application->resetScope();
            }
            $application->forgetScopedInstances();
            $application->forgetInstance('request');
            \Illuminate\Support\Facades\Request::clearResolvedInstance('request');
        }

        /**
         * Singletons whose state a request changes through a facade or an
         * injected reference: Inertia's response factory (Inertia::share(),
         * setRootView(), version()) and its SSR gateway (withoutSsr()).
         */
        private const BOOT_STATE_BINDINGS = [
            'Inertia\\ResponseFactory',
            'Inertia\\Ssr\\HttpGateway',
        ];

        /** @var \WeakMap<LaravelApplication, array<string, array{object, object}>>|null */
        private static ?\WeakMap $bootStates = null;

        /**
         * Remember the state the boot left on the singletons a request
         * changes in place, to put it back around every request.
         */
        public static function rememberBootState(LaravelApplication $root): void
        {
            $states = [];
            foreach (self::BOOT_STATE_BINDINGS as $binding) {
                if ($root->resolved($binding)) {
                    $service = self::resolvedObject($root, $binding);
                    $states[$binding] = [$service, self::copyBootState($service)];
                }
            }
            self::$bootStates ??= new \WeakMap();
            self::$bootStates[$root] = $states;
        }

        /**
         * Put the boot's state back on those singletons. The object stays the
         * same, so a service made at boot that holds it, as an injected
         * ResponseFactory, shares into the request that is running, as under
         * PHP-FPM, and into no later one. Inertia's prop objects shared at
         * boot (Inertia::scroll(), defer(), optional()) keep what they
         * resolved, so each request gets fresh copies of them. A singleton
         * the boot did not make was made by a request, through the root
         * container: it is forgotten, and the next request makes its own.
         */
        private static function resetBootState(LaravelApplication $root, LaravelApplication ...$copies): void
        {
            $states = self::$bootStates[$root] ?? [];
            foreach (self::BOOT_STATE_BINDINGS as $binding) {
                if (!$root->resolved($binding)) {
                    continue;
                }
                [$service, $boot] = $states[$binding] ?? [null, null];
                if ($boot !== null && $root->make($binding) === $service) {
                    self::restoreState($service, $boot);
                    continue;
                }
                foreach ([$root, ...$copies] as $application) {
                    $application->forgetInstance($binding);
                }
            }
        }

        private static function copyBootState(object $service): object
        {
            $boot = clone $service;
            self::restoreState($boot, $boot);

            return $boot;
        }

        private static function restoreState(object $service, object $boot): void
        {
            for ($class = new \ReflectionClass($boot); $class !== false; $class = $class->getParentClass()) {
                foreach ($class->getProperties() as $property) {
                    if (
                        $property->isStatic()
                        || $property->isReadOnly()
                        || $property->getDeclaringClass()->getName() !== $class->getName()
                    ) {
                        continue;
                    }
                    if (!$property->isInitialized($boot)) {
                        $unset = \Closure::bind(
                            function (string $name): void {
                                unset($this->{$name});
                            },
                            $service,
                            $class->getName(),
                        );
                        $unset($property->getName());
                        continue;
                    }
                    $value = $property->getValue($boot);
                    $property->setValue($service, is_array($value) ? self::copyInertiaProps($value) : $value);
                }
            }
        }

        /**
         * @param array<array-key, mixed> $values
         * @return array<array-key, mixed>
         */
        private static function copyInertiaProps(array $values): array
        {
            foreach ($values as $key => $value) {
                if (is_array($value)) {
                    $values[$key] = self::copyInertiaProps($value);
                } elseif (
                    is_object($value)
                    && !$value instanceof \Closure
                    && str_starts_with($value::class, 'Inertia\\')
                ) {
                    $values[$key] = self::copyInertiaProp($value);
                }
            }

            return $values;
        }

        /**
         * A copy of an Inertia prop object and of the Inertia prop objects it
         * holds, as an Inertia::scroll() inside an Inertia::always().
         */
        private static function copyInertiaProp(object $prop): object
        {
            $copy = clone $prop;
            for ($class = new \ReflectionClass($copy); $class !== false; $class = $class->getParentClass()) {
                foreach ($class->getProperties() as $property) {
                    if (
                        $property->isStatic()
                        || $property->isReadOnly()
                        || $property->getDeclaringClass()->getName() !== $class->getName()
                        || !$property->isInitialized($copy)
                    ) {
                        continue;
                    }
                    $value = $property->getValue($copy);
                    if (is_array($value)) {
                        $property->setValue($copy, self::copyInertiaProps($value));
                    } elseif (
                        is_object($value)
                        && !$value instanceof \Closure
                        && str_starts_with($value::class, 'Inertia\\')
                    ) {
                        $property->setValue($copy, self::copyInertiaProp($value));
                    }
                }
            }

            return $copy;
        }

        private static function callIfResolved(
            LaravelApplication $application,
            string $binding,
            string $method,
            LaravelApplication $argument,
        ): void {
            if (!$application->resolved($binding)) {
                return;
            }
            $service = self::resolvedObject($application, $binding);
            if (method_exists($service, $method)) {
                $service->{$method}($argument);
            }
        }

        private static function resolvedObject(
            LaravelApplication $application,
            string $binding,
        ): object {
            $service = $application->make($binding);
            if (!is_object($service)) {
                throw new \UnexpectedValueException("Laravel binding {$binding} must resolve to an object.");
            }

            return $service;
        }

        private static function replaceProperty(
            object $service,
            string $property,
            mixed $value,
        ): void {
            self::property($service, $property)->setValue($service, $value);
        }

        private static function propertyValue(object $service, string $property): mixed
        {
            return self::property($service, $property)->getValue($service);
        }

        private static function property(object $service, string $property): \ReflectionProperty
        {
            static $properties = [];

            $key = $service::class . "\0" . $property;

            return $properties[$key] ??= new \ReflectionProperty($service, $property);
        }

        private static function requestRoute(LaravelRequest $request): mixed
        {
            return $request->route();
        }
    }
}
