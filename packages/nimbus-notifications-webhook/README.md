# pushinbr/nimbus-notifications-webhook

[Documentation](https://pamphp.com/basics/routing/)

Signed webhook notification channel for Nimbus notifications.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the webhook notification channel support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-notifications-webhook
```

```php
$sender = new NotificationSender(['webhook' => new WebhookChannel((string) getenv('WEBHOOK_SECRET'))]);
```

Documentation: [docs/nimbus/notificacoes.md](https://github.com/push-in/pam/blob/main/docs/nimbus/notificacoes.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-notifications-webhook`); `push-in/nimbus-notifications-webhook` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
cd packages/nimbus-notifications-webhook
composer config repositories.monorepo '{"type": "path", "url": "../*", "options": {"symlink": true}}'
composer update && composer test
```

## License

Apache-2.0. See [LICENSE](LICENSE).
