# pushinbr/nimbus-socialite

[Documentation](https://pamphp.com/basics/routing/)

OAuth 2 social login for Nimbus account routes, over league/oauth2-client.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the social login support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-socialite
```

```php
$social = new SocialLogin(['google' => $google], new RedisOAuthStateStore($redis), $users, $tokens);
(new AuthRoutes(tokens: $pairs, social: $social))->register($app, '/auth');
```

Documentation: [docs/nimbus/autenticacao.md](https://github.com/push-in/pam/blob/main/docs/nimbus/autenticacao.md).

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

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-socialite`); `push-in/nimbus-socialite` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
cd packages/nimbus-socialite
composer config repositories.monorepo '{"type": "path", "url": "../*", "options": {"symlink": true}}'
composer update && composer test
```

## License

Apache-2.0. See [LICENSE](LICENSE).
