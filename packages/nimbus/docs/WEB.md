# Web: sessions, CSRF, views and translation (optional)

Part of the [Nimbus documentation](../README.md).

API apps need none of this. For server-rendered pages, register the providers:

```php
use Nimbus\Http\CookieCodec;
use Nimbus\Redis\RedisSessionStore;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Translation\TranslationServiceProvider;
use Nimbus\View\ViewServiceProvider;

$app->provider(new SessionServiceProvider(new RedisSessionStore($redis), cookies: CookieCodec::fromEnvironment()));
$app->provider(new TranslationServiceProvider(__DIR__ . '/lang', 'pt_BR'));
$app->provider(new ViewServiceProvider(__DIR__ . '/resources/views'));
```

`SessionServiceProvider` adds, in order, method override (`_method`), encrypted cookies, the session
and CSRF checks. Sessions are stored as JSON in Redis, the database (`SessionTablesMigration`), files
or memory, and are only written when the request used them. Inject `Session` (flash data, old input,
errors, `regenerate()`), `CookieJar` and `RequestCookies`; `SessionAuthenticator::login()` regenerates
the session id. CSRF accepts `_token`, `X-CSRF-TOKEN` or `X-XSRF-TOKEN` and skips bearer requests.

Templates live in `resources/views/**/*.nim.php` and are compiled once per worker:

```blade
<x-layout title="Products">
    @foreach ($products as $product)
        <x-card :product="$product" class="mb-4">
            <x-slot:footer>{{ __('products.price', ['value' => $product->price]) }}</x-slot>
        </x-card>
    @endforeach
    <form method="POST" action="/products">@csrf
        <input name="name" value="{{ old('name') }}"> @error('name') {{ $message }} @enderror
    </form>
</x-layout>
```

```php
// resources/views/components/card.nim.php
@props(['product'])
<div {{ $attributes->merge(['class' => 'card']) }}>{{ $product->name }} {{ $footer ?? '' }}</div>
```

Return `view('products.index', ['products' => $products])` (or `$views->make()` from an injected
`ViewFactory`) from a route. Class components extend `Nimbus\View\Component` in `app/Views/`.
`pam vendor/bin/nimbus-views check` compiles every template and fails with `file:line: message`.
Translations come from `lang/{locale}/*.php` and `lang/{locale}.json` (`__('messages.welcome', ['name'
=> $name])`, `trans_choice()`); the locale is per request (`?lang=`, session, `Accept-Language`).

## Admin panel over Arcano (optional)

`Nimbus\Admin` serves CRUD pages for Arcano entities, with the fields read from their `#[Column]`
attributes and belongs-to relations:

```php
use Nimbus\Admin\Admin;

Admin::panel($app, '/admin', loginUrl: '/login')
    ->resource(ProductAdmin::class)   // an AdminResource subclass
    ->resource(Category::class);      // or just the entity, with the defaults

$app->gate()->define('viewAdmin', static fn (User $user): bool => $user->isAdmin);
```

Lists have search, filters (booleans, selects, belongs-to), sorting, pagination and bulk actions;
forms validate through the field rules (column size, `#[Max]`/`#[Min]`/... on the entity) or an
`Input` class. Every route needs `viewAdmin`; with a Gate policy the entity also needs `viewAny`,
`create`, `update` and `delete`. It requires the session (CSRF) and an `Authenticator`; templates are
`.nim.php` with a solid CSS (light and dark) and an optional 2 KB script. `pam make:admin Product`
creates `app/Admin/ProductAdmin.php`.
