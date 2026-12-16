# pushinbr/nimbus-notifications-push

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/notificacoes.md)

APNs and FCM push notification channel for Nimbus notifications.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the push notification channel support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-notifications-push
```

```php
use Nimbus\Notifications\NotificationSender;
use Nimbus\Notifications\Push\FcmProvider;
use Nimbus\Notifications\Push\PushChannel;

$sender = new NotificationSender([
    'push' => new PushChannel(fcm: FcmProvider::fromServiceAccountFile('/run/secrets/fcm.json')),
]);
```

With `Notifier::sendLater()` each device gets its own job: a device that answers
503 or 429 is retried (and finally dead-lettered) alone, without pushing the
notification again to the user's other devices, and `onInvalidToken` runs once
per token.

Documentation: [docs/nimbus/notificacoes.md](https://github.com/push-in/pam/blob/main/docs/nimbus/notificacoes.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-notifications-push`); `push-in/nimbus-notifications-push` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-notifications-push
```

## License

Apache-2.0. See [LICENSE](LICENSE).
