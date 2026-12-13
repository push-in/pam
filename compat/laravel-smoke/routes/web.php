<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Blade;
use Inertia\Inertia;

// A visitor's page whose layout keeps the worker past requestTimeoutMs after
// the page's sections were rendered into the shared view factory (#338).
Route::get('/timeout/page/{owner}', static fn (string $owner) => view('timeout.page', [
    'owner' => $owner,
    'secret' => $owner === 'alice' ? 'ALICE-PRIVATE-BALANCE-1234' : 'nothing private',
    'spin' => $owner === 'alice',
]));

Route::get('/session', static function (Request $request): array {
    $previous = $request->session()->get('count', 0);
    $count = is_int($previous) ? $previous + 1 : 1;
    $request->session()->put('count', $count);

    return ['count' => $count];
});

// A page whose layout leaves through exit() after the page's content, as an
// exit() after a redirect header or a forgotten dd() does (push-in/pam-team#361).
Route::get('/bailout/page/{who}', static fn (Request $request, string $who) => view('bailout.page', [
    'who' => $who,
    'secret' => strtoupper($who) . '-PRIVATE-BALANCE-1234',
    'exitAfterContent' => $request->boolean('exit'),
]));

Route::get('/session-id', static fn (Request $request): array => ['id' => $request->session()->getId()]);

// A status message for the next request only: redirect()->with() flashes it.
Route::get('/flash/redirect', static fn () => redirect('/flash/read')->with('status', 'saved'));

Route::get('/flash/read', static fn (Request $request): array => ['status' => $request->session()->get('status')]);

Route::get('/livewire-page', static fn () => response(Blade::render(
    '<!DOCTYPE html><html><head><title>page</title></head><body><livewire:pam-laravel-compatibility /></body></html>',
)));

Route::get('/csrf', static fn (): array => ['token' => csrf_token()]);

Route::post('/csrf', static fn (): array => ['accepted' => true]);

Route::get('/cookie', static fn (): JsonResponse => response()
    ->json(['cookie' => true])
    ->cookie('pam_laravel', 'compatible', 5, '/', null, false, true, false, 'Lax'));

Route::get('/inertia-contract', static fn () => Inertia::render('Compatibility', [
    'message' => 'inertia-compatible',
]));

// The middleware shares `flash` with the visitor who has one; the provider
// shared `app` at boot (push-in/pam-team#250).
Route::get('/inertia/flash', static fn () => redirect('/inertia/page')->with('status', 'saved-by-alice'));

Route::get('/inertia/page', static fn () => Inertia::render('Shared'))
    ->middleware(PamLaravelInertiaMiddleware::class);

// The toaster was made at boot with the factory (push-in/pam-team#250).
Route::get('/inertia/toast', static function () {
    app(PamLaravelToaster::class)->success('toast-for-dave');

    return Inertia::render('Shared');
})->middleware(PamLaravelInertiaMiddleware::class);

Route::get('/inertia/without-ssr', static fn (): array => [
    'excluded' => (new ReflectionProperty(\Inertia\Ssr\HttpGateway::class, 'except'))
        ->getValue(app(\Inertia\Ssr\HttpGateway::class)),
])->middleware(PamLaravelSsrMiddleware::class);

Route::get('/livewire-contract', static fn () => response(Blade::render(
    '<livewire:pam-laravel-compatibility />',
)));

// A visitor signs in, writes the session and queues a cookie, all on
// services every request of the worker shares, and then leaves something
// behind: an open transaction, one whose after-rollback callback throws (so
// the rollback after the request fails), or a cancelled request whose cleanup
// waits again. The next visitor, with no cookie, must get none of it.
Route::get('/identity/sign-in/{left}', static function (string $left): array {
    Auth::guard('web')->setUser(new GenericUser(['id' => 42, 'name' => 'alice']));
    session()->put('owner', 'alice');
    Cookie::queue('pam_remember', 'alice-remember-token', 5);
    if ($left === 'cancelled') {
        try {
            \Pam\Async\delay(3.0);
        } finally {
            \Pam\Async\delay(0.2);
        }
    } elseif ($left === 'transaction' || $left === 'throwing-rollback') {
        DB::beginTransaction();
        if ($left === 'throwing-rollback') {
            DB::afterRollBack(static function (): never {
                throw new RuntimeException('The after-rollback callback failed.');
            });
        }
    }

    return ['left' => $left];
});

Route::get('/identity', static function (): array {
    $user = Auth::guard('web')->user();

    return [
        'user' => $user?->getAuthIdentifier(),
        'owner' => session('owner'),
    ];
});

// "123" is a valid header name, but PHP stores the key as an int (push-in/pam-team#674).
Route::get('/numeric-header', static fn () => response('numeric')->header('123', 'num'));
