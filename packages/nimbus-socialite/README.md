# pushinbr/nimbus-socialite

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/autenticacao.md)

OAuth 2 social login for Nimbus account routes, over league/oauth2-client.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the social login support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-socialite pushinbr/nimbus-redis league/oauth2-google
```

The package only suggests the other two, and the example needs both:
`RedisOAuthStateStore` takes a `Nimbus\Redis\Connection` from `pushinbr/nimbus-redis`,
and each login needs the `league/oauth2-client` provider package of its service
(`league/oauth2-google` gives the `$google` below, `league/oauth2-github` the GitHub one).

```php
use Nimbus\Auth\AuthRoutes;
use Nimbus\Auth\OAuth\SocialLogin;
use Nimbus\Redis\RedisOAuthStateStore;

$social = new SocialLogin(['google' => $google], new RedisOAuthStateStore($redis), $users, $tokens);
(new AuthRoutes(tokens: $pairs, social: $social))->register($app, '/auth');
```

Documentation: [docs/nimbus/autenticacao.md](https://github.com/push-in/pam/blob/main/docs/nimbus/autenticacao.md).

## Providers inside PAM

league/oauth2-client talks to providers with Guzzle, and Guzzle blocks the whole PAM worker:
while a provider answers the code exchange or the profile request (200–800 ms for Google or
GitHub, more when it is slow), every other route of that worker waits. Give each provider the
client of `OAuthHttpHandler::client()` as its `httpClient`:

```php
use League\OAuth2\Client\Provider\Google;
use Nimbus\Auth\OAuth\OAuthHttpHandler;

$google = new Google([...], ['httpClient' => OAuthHttpHandler::client(['timeout' => 10])]);
```

Inside PAM the requests then go through the runtime's HTTP client (the `PamTransport` of
`Nimbus\Http\Client\Http`), which suspends only the login request. `Http::fake()` answers them
in tests. Guzzle's middleware still runs (redirects, cookies, `http_errors`), and a request
without `timeout` gets 30 seconds.

Guzzle's own handler still sends the request, as before, outside PAM and when the request
needs what PAM's client does not offer: a proxy, a client certificate, a CA file in `verify`,
a sink, a streamed response, progress callbacks, HTTP/2 or a compressed response. A provider
created without the client keeps Guzzle's handler as well.

## Linking an identity to an account

> **Never find the user by the e-mail address the provider returns alone.** Whoever creates
> an account at a provider with someone else's address and leaves it unverified, or uses a
> provider whose tenant owner sets the address (Entra ID, the "nOAuth" class), gets into that
> person's account.

Your `SocialUserResolver` decides who logs in. The reference one,
[`tests/Fixtures/ReferenceSocialUsers.php`](tests/Fixtures/ReferenceSocialUsers.php) (tested in
`tests/Auth/ReferenceSocialUsersTest.php`), works like this:

- It finds an identity by the `(provider, id)` pair, kept in a table with a unique key on it.
- It joins an existing account by e-mail only when the provider verified the address
  (`$identity->emailVerified`), the provider is trusted for the address's domain, and the
  account verified the address too. Otherwise it answers 409, and the person signs in and
  links the provider from the account.
- A new account keeps only an address the provider vouches for.
- It never uses `name` or `email` for authorization.
- Create the user and the link in one transaction: otherwise two concurrent callbacks for the
  same new identity create two users, and the second fails on the unique key.

`emailVerified` is `true` only when the provider sends `email_verified` or `verified_email`.
Google does; GitHub does not.

With `DatabaseOAuthStateStore`, schedule `prune()` daily to delete logins that were started and
never finished.

## Evaluated packages

Checked on Packagist (search `guzzle fiber`, `guzzle revolt`, `guzzle handler`) on 2026-12-11 before
writing `OAuthHttpHandler` (downloads: total / last month).

| Package | Downloads | License | Latest | Decision |
| --- | --- | --- | --- | --- |
| `amphp/http-client-guzzle-adapter` | 58.5k / 2.1k | MIT | 1.1.4 (2026-11-29) | Not used. It sends through amphp/http-client on the Revolt loop; inside PAM a Revolt loop runs until its future completes and holds the worker meanwhile (`docs/compatibility.md`, "Event loops de terceiros"), so the worker still blocks. |
| `fiber-interop/guzzle` | 6 / 0 | MIT | 0.3.0 (2026-10-19) | Not used: no users, and it needs a fiber-interop adapter for PAM's loop that does not exist. |

`OAuthHttpHandler` is a Guzzle handler over the HTTP client Nimbus already has, so the package
gains no dependency (Guzzle comes with league/oauth2-client and is now required directly).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-socialite`); `push-in/nimbus-socialite` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-socialite
```

## License

Apache-2.0. See [LICENSE](LICENSE).
