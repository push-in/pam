<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

Route::get('/ping', static fn (): array => ['message' => 'pong']);

// Symfony's Response::send() sends a raw `HTTP/1.1 200 OK` status line.
Route::get('/send', static fn () => response('sent')->send());

Route::get('/packages', static fn (): array => [
    'horizon' => class_exists(\Laravel\Horizon\HorizonServiceProvider::class),
    'inertia' => class_exists(\Inertia\ServiceProvider::class),
    'livewire' => class_exists(\Livewire\LivewireServiceProvider::class),
    'pulse' => class_exists(\Laravel\Pulse\PulseServiceProvider::class),
    'reverb' => class_exists(\Laravel\Reverb\ReverbServiceProvider::class),
    'sanctum' => class_exists(\Laravel\Sanctum\SanctumServiceProvider::class),
    'scout' => class_exists(\Laravel\Scout\ScoutServiceProvider::class),
    'socialite' => class_exists(\Laravel\Socialite\SocialiteServiceProvider::class),
    'telescope' => class_exists(\Laravel\Telescope\TelescopeServiceProvider::class),
]);

Route::get('/storage-path', static fn (): array => [
    'path' => storage_path(),
]);

Route::get('/locale/{locale}', static function (string $locale): array {
    app()->setLocale($locale);

    return [
        'application' => app()->getLocale(),
        'translator' => trans()->getLocale(),
    ];
});

Route::get('/locale', static fn (): array => [
    'application' => app()->getLocale(),
    'translator' => trans()->getLocale(),
]);

Route::get('/socialite-redirect', static function (): array {
    $factoryContract = 'Laravel\\Socialite\\Contracts\\Factory';
    abort_unless(
        interface_exists($factoryContract),
        404,
    );
    config()->set('services.github', [
        'client_id' => 'pam-client',
        'client_secret' => 'pam-secret',
        'redirect' => 'http://127.0.0.1/auth/callback',
    ]);
    $factory = app($factoryContract);
    if (!is_object($factory) || !method_exists($factory, 'driver')) {
        throw new UnexpectedValueException('Socialite factory is unavailable.');
    }
    $provider = $factory->driver('github');
    if (
        !is_object($provider)
        || !method_exists($provider, 'stateless')
        || !method_exists($provider, 'redirect')
    ) {
        throw new UnexpectedValueException('Socialite provider is invalid.');
    }
    $provider->stateless();
    $response = $provider->redirect();
    if (!is_object($response) || !method_exists($response, 'getTargetUrl')) {
        throw new UnexpectedValueException('Socialite redirect response is invalid.');
    }
    $redirect = $response->getTargetUrl();
    if (!is_string($redirect)) {
        throw new UnexpectedValueException('Socialite redirect target is invalid.');
    }

    return ['redirect' => $redirect];
});

Route::post('/sanctum/token', static function (): array {
    PamLaravelCompatibilitySchema::ensure();
    $user = PamLaravelUser::query()->firstOrCreate(
        ['email' => 'pam@example.test'],
        [
            'name' => 'PAM Laravel',
            'password' => password_hash('compatibility', PASSWORD_ARGON2ID),
        ],
    );

    return ['token' => $user->createToken('pam-compatibility')->plainTextToken];
});

Route::middleware('auth:sanctum')->get('/sanctum/user', static function (Request $request): array {
    $user = $request->user();
    if (!$user instanceof PamLaravelUser) {
        throw new UnexpectedValueException('Sanctum returned an unexpected user type.');
    }
    $email = $user->getAttribute('email');
    if (!is_string($email)) {
        throw new UnexpectedValueException('Sanctum user email is invalid.');
    }

    return [
        'id' => $user->getAuthIdentifier(),
        'email' => $email,
    ];
});

Route::get('/scout/{term}', static function (string $term): array {
    PamLaravelCompatibilitySchema::ensure();

    return [
        'emails' => PamLaravelUser::search($term)->get()->pluck('email')->values()->all(),
    ];
});

Route::post('/echo', static fn (Request $request): array => [
    'value' => $request->input('value'),
    'header' => $request->header('x-pam-test'),
]);

Route::post('/validate', static function (Request $request): array {
    $validated = $request->validate([
        'email' => ['required', 'email'],
        'count' => ['required', 'integer', 'min:1'],
    ]);

    return ['validated' => $validated];
});

Route::post('/upload', static function (Request $request): array {
    $request->validate([
        'description' => ['required', 'string'],
        'document' => ['required', 'file', 'mimetypes:text/plain', 'max:64'],
    ]);
    $file = $request->file('document');
    if (!$file instanceof UploadedFile) {
        throw new UnexpectedValueException('Laravel did not normalize the uploaded file.');
    }

    return [
        'description' => $request->string('description')->toString(),
        'name' => $file->getClientOriginalName(),
        'size' => $file->getSize(),
        'contents' => $file->get(),
    ];
});

Route::get('/auth', static function (): array {
    $user = Auth::guard('pam-token')->user();

    return [
        'authenticated' => $user !== null,
        'id' => $user?->getAuthIdentifier(),
    ];
});

Route::put('/cache/{value}', static function (string $value): array {
    Cache::put('pam-laravel-cache', $value, 60);

    return ['value' => Cache::get('pam-laravel-cache')];
});

Route::get('/cache', static fn (): array => [
    'value' => Cache::get('pam-laravel-cache'),
]);

Route::post('/database/{value}', static function (string $value): array {
    if (!Schema::hasTable('pam_items')) {
        Schema::create('pam_items', static function ($table): void {
            $table->id();
            $table->string('value');
            $table->timestamps();
        });
    }

    DB::transaction(static function () use ($value): void {
        DB::table('pam_items')->insert([
            'value' => $value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    return [
        'count' => DB::table('pam_items')->count(),
        'latest' => DB::table('pam_items')->latest('id')->value('value'),
    ];
});

Route::post('/sync-job/{value}', static function (string $value): array {
    Bus::dispatchSync(new PamLaravelSyncJob($value));

    return ['value' => Cache::get('pam-sync-job')];
});

Route::get('/container-injection/{value}', static function (string $value): array {
    app()->instance(
        PamLaravelRequestContext::class,
        new PamLaravelRequestContext($value),
    );
    $eventResponses = Event::dispatch(new PamLaravelInjectedEvent());

    return [
        'event' => $eventResponses[0] ?? null,
        'bus' => Bus::dispatchSync(new PamLaravelInjectedSyncJob()),
    ];
});

Route::put('/filesystem/{value}', static function (string $value): array {
    $path = 'pam-compatibility.txt';
    Storage::disk('local')->put($path, $value);
    $contents = Storage::disk('local')->get($path);
    Storage::disk('local')->delete($path);

    return ['contents' => $contents];
});

Route::get('/state/{value}', static function (string $value): array {
    app()->instance('pam.smoke.request-value', $value);

    return ['value' => app('pam.smoke.request-value')];
});

Route::get('/state', static fn (): array => [
    'leaked' => app()->bound('pam.smoke.request-value')
        || app()->bound('pam.smoke.concurrent-value'),
]);

// The application object itself (the App facade, app('app') and an injected
// Application) is the request's too: what a request binds or sets as its
// locale through it is gone for the next one.
Route::get('/application-state/{value}', static function (Application $application, string $value): array {
    $binding = app('app');
    if (!$binding instanceof Application) {
        throw new UnexpectedValueException('The app binding is not an application.');
    }
    App::instance('pam.smoke.facade-value', $value);
    $binding->instance('pam.smoke.binding-value', $value);
    $application->instance('pam.smoke.injected-value', $value);

    return [
        'facade' => App::make('pam.smoke.facade-value'),
        'binding' => $binding->make('pam.smoke.binding-value'),
        'injected' => $application->make('pam.smoke.injected-value'),
    ];
});

Route::get('/application-state', static fn (): array => [
    'leaked' => array_values(array_filter(
        ['pam.smoke.facade-value', 'pam.smoke.binding-value', 'pam.smoke.injected-value'],
        static fn (string $key): bool => app()->bound($key),
    )),
    'sandbox' => App::getFacadeRoot() === app()
        && app('app') === app()
        && app(Application::class) === app()
        && app(\Illuminate\Container\Container::class) === app(),
]);

Route::get('/port', static fn (Request $request): array => [
    'port' => $request->getPort(),
    'url' => url('/next'),
]);

// Without the session middleware, the session store is the one the
// previous request used.
Route::get('/session-id', static fn (): array => [
    'id' => app(\Illuminate\Contracts\Session\Session::class)->getId(),
]);

// The API group has no cookie middleware, so a cookie queued here is never
// sent with this response.
Route::get('/queued-cookie/{value}', static function (string $value): array {
    Cookie::queue('pam_queued', $value, 5);

    return ['queued' => Cookie::hasQueued('pam_queued')];
});

// Transactions a request leaves open on the connection the worker shares:
// returned before its commit, failed after beginTransaction(), and with the
// connection lost, so that the rollback after the request fails as well.
Route::post('/transaction/left-open', static function (): array {
    DB::beginTransaction();
    DB::table('pam_items')->insert(['value' => 'left-open', 'created_at' => now(), 'updated_at' => now()]);

    return ['level' => DB::transactionLevel()];
});

Route::post('/transaction/failed', static function (): never {
    DB::beginTransaction();
    DB::table('pam_items')->insert(['value' => 'failed', 'created_at' => now(), 'updated_at' => now()]);

    throw new RuntimeException('The request failed inside its transaction.');
});

Route::post('/transaction/lost', static function (): array {
    DB::beginTransaction();
    DB::table('pam_items')->insert(['value' => 'lost', 'created_at' => now(), 'updated_at' => now()]);
    // The server goes away: the session, and its transaction, end with it.
    (new ReflectionProperty(\Illuminate\Database\Connection::class, 'pdo'))->setValue(
        DB::connection(),
        new class () {
            public function inTransaction(): bool
            {
                throw new PDOException('SQLSTATE[08006] [7] no connection to the server');
            }
        },
    );

    return ['level' => DB::transactionLevel()];
});

// A request that leaves through exit() inside its transaction: no finally
// runs, so nothing rolls it back on the connection the worker shares
// (push-in/pam-team#361).
Route::post('/transaction/exit', static function (): never {
    DB::beginTransaction();
    DB::table('pam_items')->insert(['value' => 'exited', 'created_at' => now(), 'updated_at' => now()]);

    exit(0);
});

// Kept the worker past requestTimeoutMs with the transaction open: a loop
// without a call, which pam start's JIT compiles (push-in/pam-team#338).
Route::post('/transaction/spinning', static function (): array {
    DB::beginTransaction();
    DB::table('pam_items')->insert(['value' => 'spinning', 'created_at' => now(), 'updated_at' => now()]);
    $spins = 0;
    while ($spins >= 0) {
        $spins = ($spins + 1) & 0x3fffffff;
    }

    return ['level' => DB::transactionLevel()];
});

Route::get('/transaction', static fn (): array => [
    'level' => DB::transactionLevel(),
    'values' => DB::table('pam_items')->orderBy('id')->pluck('value')->all(),
]);

// A transaction left open with work for its commit, and an after-rollback
// callback that throws: the rollback after the request fails, and the
// abandoned transaction's after-commit work must never run, not even when a
// later request commits on the same connection.
Route::post('/transaction/abandoned', static function (): array {
    Cache::forget('pam_abandoned_after_commit');
    DB::beginTransaction();
    DB::afterCommit(static function (): void {
        Cache::put('pam_abandoned_after_commit', 'ran');
    });
    DB::afterRollBack(static function (): never {
        throw new RuntimeException('The after-rollback callback failed.');
    });

    return ['level' => DB::transactionLevel()];
});

Route::post('/transaction/committed-after-abandoned', static function (): array {
    DB::transaction(static fn (): int => DB::table('pam_items')->count());

    return ['abandoned_after_commit' => Cache::get('pam_abandoned_after_commit')];
});

// A query listener a request registers hears that request's queries, never
// the next request's SQL and bindings. What it heard goes to the array cache
// store, which every request of the worker shares.
Route::get('/query-listener/listen', static function (): array {
    Cache::forget('pam_heard_queries');
    Event::listen(QueryExecuted::class, static function (QueryExecuted $query): void {
        $heard = Cache::get('pam_heard_queries', []);
        $heard = is_array($heard) ? $heard : [];
        $heard[] = $query->sql . ' ' . json_encode($query->bindings);
        Cache::put('pam_heard_queries', $heard);
    });
    DB::table('pam_items')->where('value', 'heard-by-its-own-request')->count();

    return ['listening' => true];
});

// The listeners a request registers hear that request's own queries, cache
// events and log messages, also from the second request of the worker on,
// when the connection, the cache repositories and the log channel were made
// by an earlier request. A store configured without events stays without.
// Nothing the worker keeps may hold an earlier request's dispatcher (and,
// through it, that request's container): the one of the previous request is
// gone once it ended.
Route::get('/request-listeners', static function (): array {
    static $previousDispatcher = null;
    gc_collect_cycles();
    $previousAlive = $previousDispatcher instanceof WeakReference && $previousDispatcher->get() !== null;
    $dispatcher = app('events');
    $previousDispatcher = is_object($dispatcher) ? WeakReference::create($dispatcher) : null;
    config(['cache.stores.pam-quiet' => ['driver' => 'array', 'events' => false]]);
    $heard = ['query' => 0, 'cache' => 0, 'quiet_cache' => 0, 'log' => 0, 'previous_dispatcher_alive' => $previousAlive];
    Event::listen(QueryExecuted::class, static function () use (&$heard): void {
        $heard['query']++;
    });
    Event::listen(CacheMissed::class, static function (CacheMissed $event) use (&$heard): void {
        $heard[$event->storeName === 'pam-quiet' ? 'quiet_cache' : 'cache']++;
    });
    Event::listen(MessageLogged::class, static function () use (&$heard): void {
        $heard['log']++;
    });
    DB::select('select 1');
    Cache::store('array')->get('pam-missing-' . bin2hex(random_bytes(8)));
    Cache::store('pam-quiet')->get('pam-missing-' . bin2hex(random_bytes(8)));
    Log::info('pam request listener probe');

    return $heard;
});

Route::get('/query-listener/query/{value}', static fn (string $value): array => [
    'count' => DB::table('pam_items')->where('value', $value)->count(),
]);

Route::get('/query-listener/heard', static fn (): array => [
    'heard' => Cache::get('pam_heard_queries', []),
]);

// A request with a query listener of its own leaves a transaction whose
// rollback fails, so the bridge closes the connection. Services made before
// keep the connection object (here the database queue; in an app also the
// database session handler): they must go on using the connection every
// request shares, with the current request's event dispatcher.
Route::post('/query-listener/listen-and-abandon', static function (): array {
    Cache::forget('pam_heard_queries');
    Event::listen(QueryExecuted::class, static function (QueryExecuted $query): void {
        $heard = Cache::get('pam_heard_queries', []);
        $heard = is_array($heard) ? $heard : [];
        $heard[] = $query->sql . ' ' . json_encode($query->bindings);
        Cache::put('pam_heard_queries', $heard);
    });
    DB::beginTransaction();
    DB::afterRollBack(static function (): never {
        throw new RuntimeException('The after-rollback callback failed.');
    });

    return ['level' => DB::transactionLevel()];
});

// A job pushed inside a transaction that rolls back is never queued.
Route::post('/queue/push-and-roll-back/{queue}', static function (string $queue): array {
    try {
        DB::transaction(static function () use ($queue): never {
            Queue::connection('database')->pushRaw('{}', $queue);

            throw new RuntimeException('Roll the transaction back.');
        });
    } catch (RuntimeException) {
        // Expected: the transaction rolled back.
    }

    return ['jobs' => DB::table('jobs')->where('queue', $queue)->count()];
});

// Every request's database connections report their transactions to the
// manager that after-commit events wait on: an event dispatched in a
// transaction reaches its listeners once that transaction commits, and never
// when it rolls back.
Route::get('/after-commit', static function (): array {
    $delivered = [];
    Event::listen(
        PamLaravelAfterCommitEvent::class,
        static function (PamLaravelAfterCommitEvent $event) use (&$delivered): void {
            $delivered[] = $event->transaction . '@' . DB::transactionLevel();
        },
    );

    try {
        DB::transaction(static function (): void {
            Event::dispatch(new PamLaravelAfterCommitEvent('rolled-back'));

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }
    DB::transaction(static function (): void {
        Event::dispatch(new PamLaravelAfterCommitEvent('committed'));
    });

    return ['delivered' => $delivered];
});

Route::get('/application-locale/{locale}', static function (string $locale): array {
    App::setLocale($locale);

    return [
        'application' => App::getLocale(),
        'translator' => trans()->getLocale(),
        'carbon' => Carbon::getLocale(),
    ];
});

Route::get('/application-locale', static fn (): array => [
    'application' => App::getLocale(),
    'translator' => trans()->getLocale(),
    'carbon' => Carbon::getLocale(),
]);

Route::get('/hold/{value}', static function (string $value): array {
    app()->instance('pam.smoke.concurrent-value', $value);
    \Pam\Async\delay(0.25);

    return ['value' => app('pam.smoke.concurrent-value')];
});

Route::get('/stream', static function () {
    return response()->stream(static function (): void {
        echo 'pam-stream-first|';
        ob_flush();
        \Pam\Async\delay(0.25);
        echo str_repeat('s', 128 * 1024);
        echo '|pam-stream-last';
    }, 200, ['content-type' => 'text/plain; charset=utf-8']);
});

Route::get('/stream-blocking', static function () {
    // Blocks the PHP thread between chunks, like the readiness matrix's /_r/stream.
    return response()->stream(static function (): void {
        echo 'pam-blocking-first|';
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
        usleep(700_000);
        echo '|pam-blocking-last';
    }, 200, ['content-type' => 'text/plain; charset=utf-8']);
});
Route::get('/stream-unbounded', static function () {
    return response()->stream(static function (): void {
        for ($chunk = 0; $chunk < 2_048; ++$chunk) {
            echo str_repeat('b', 64 * 1024);
            ob_flush();
        }
    }, 200, ['content-type' => 'application/octet-stream']);
});

Route::get('/download', static function () {
    return response()->download(
        base_path('fixtures/download.txt'),
        'pam-download.txt',
        ['content-type' => 'text/plain; charset=utf-8'],
    );
});

Route::get('/oversized', static fn () => response(str_repeat('x', 256 * 1024)));
