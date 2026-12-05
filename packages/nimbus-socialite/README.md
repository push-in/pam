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
