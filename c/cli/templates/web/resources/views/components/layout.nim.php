@props(['title'])
<!DOCTYPE html>
<html lang="{{ __('app.html_lang') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · {{ __('app.name') }}</title>
    <link rel="stylesheet" href="/app.css">
</head>
<body>
    <header>
        <a href="/">{{ __('app.name') }}</a>
        @auth
            <form method="POST" action="/logout">@csrf<button class="link" type="submit">{{ __('auth.logout') }}</button></form>
        @endauth
    </header>
    <main>{{ $slot }}</main>
    <footer>
        <span>{{ __('app.name') }}</span>
        <span><a href="/locale/pt_BR">Português</a> · <a href="/locale/en">English</a></span>
    </footer>
</body>
</html>
