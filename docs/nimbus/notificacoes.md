# Notificações

`Nimbus\Notifications` envia uma `Notification` pelos canais que o método `via()` devolve: `mail`, `push`, `database` e `webhook`, ou canais próprios (`NotificationChannel`). Para um e-mail avulso, sem notificação, use o [`Mailer`](./email.md).

O destinatário implementa `Notifiable`. O trait `RoutesNotifications` lê métodos `routeNotificationFor<Canal>()`, a propriedade `email` para e-mail e a propriedade `id` para a chave gravada.

```php
use Nimbus\Notifications\Notifiable;
use Nimbus\Notifications\RoutesNotifications;

#[Entity(role: 'user', table: 'users')]
class User implements Notifiable
{
    use RoutesNotifications;

    // ... colunas id, email

    public function routeNotificationForPush(): array
    {
        return $this->deviceTokens;   // PushTarget ou strings 'fcm:<token>' / 'apns:<token>'
    }
}
```

## Uma notificação

```php
use Nimbus\Notifications\Mail\MailMessage;
use Nimbus\Notifications\Notifiable;
use Nimbus\Notifications\Notification;
use Nimbus\Notifications\Push\PushMessage;
use Nimbus\Notifications\Webhook\WebhookMessage;

final class InvoicePaid extends Notification
{
    public function __construct(private readonly Invoice $invoice) {}

    public function via(Notifiable $notifiable): array
    {
        return ['mail', 'push', 'database', 'webhook'];
    }

    public function toMail(Notifiable $notifiable): MailMessage
    {
        return MailMessage::make()
            ->subject("Fatura {$this->invoice->number} paga")
            ->greeting('Olá')
            ->line('Recebemos o seu pagamento.')
            ->action('Ver fatura', $this->invoice->url);
    }

    public function toPush(Notifiable $notifiable): PushMessage
    {
        return PushMessage::make('Fatura paga', $this->invoice->number)
            ->data(['invoice' => $this->invoice->id])
            ->collapseKey('invoices');
    }

    public function toDatabase(Notifiable $notifiable): array
    {
        return ['invoice' => $this->invoice->id, 'amount_in_cents' => $this->invoice->amountInCents];
    }

    public function toWebhook(Notifiable $notifiable): WebhookMessage
    {
        return WebhookMessage::make(['invoice' => $this->invoice->id])->event('invoice.paid');
    }
}
```

## Configurar e enviar

```php
use Nimbus\Notifications\Database\DatabaseChannel;
use Nimbus\Notifications\Mail\MailChannel;
use Nimbus\Notifications\NotificationSender;
use Nimbus\Notifications\Notifier;
use Nimbus\Notifications\Push\ApnsProvider;
use Nimbus\Notifications\Push\FcmProvider;
use Nimbus\Notifications\Push\PushChannel;
use Nimbus\Notifications\Push\PushTarget;
use Nimbus\Notifications\Webhook\WebhookChannel;

$sender = new NotificationSender([
    'mail' => MailChannel::fromEnvironment(),
    'push' => new PushChannel(
        FcmProvider::fromServiceAccountFile('/run/secrets/firebase.json'),
        ApnsProvider::fromKeyFile('TEAMID', 'KEYID', '/run/secrets/apns.p8', 'com.example.app'),
        onInvalidToken: static fn (PushTarget $target) => $devices->forget($target->token),
    ),
    'database' => new DatabaseChannel($databases),
    'webhook' => new WebhookChannel((string) getenv('WEBHOOK_SECRET')),
]);
$notifier = new Notifier($sender, $queue);

$notifier->send($user, new InvoicePaid($invoice));        // agora
$notifier->sendLater($users, new InvoicePaid($invoice));  // um job por usuário e canal (por aparelho no push)
```

Para `sendLater()`, registre `SendNotificationJob` no `JobCodec` e rode `SendNotificationHandler` num `JobWorker` ([Filas](./filas.md)). Os canais renderizam a notificação na hora de enfileirar, então o payload do job é JSON simples e o worker não recarrega o destinatário. Falhas temporárias (timeout, HTTP 408/429/5xx, erro SMTP) voltam como `JobOutcome::Retry`; falhas permanentes (outros 4xx, endereço inválido) vão para dead-letter. Sobrescreva `maximumAttempts()` e `delaySeconds()` na notificação para ajustar. Um canal cujo payload reúne entregas independentes implementa `SplitsDeliveries`: o `sendLater()` enfileira um job por parte, e a nova tentativa ou o dead-letter repetem só a parte que falhou. O canal `push` divide por aparelho.

## Canais

### E-mail

Usa o `symfony/mailer` (`pam composer require symfony/mailer`). `MailChannel::fromEnvironment()` lê `MAILER_DSN`, ou `MAIL_MAILER` como DSN ou `smtp` com `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME` e `MAIL_PASSWORD`, além de `MAIL_FROM_ADDRESS` e `MAIL_FROM_NAME`. O destino pode ser um endereço, uma lista ou um mapa `endereço => nome`. `html()` e `text()` substituem os corpos gerados. `MAILER_DSN=null://null` descarta os e-mails (útil em desenvolvimento).

### Push

> Pacote `pushinbr/nimbus-notifications-push` (separado do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-notifications-push`. Namespaces e classes não mudaram.

Os destinos são objetos `PushTarget` ou strings `fcm:<token>` e `apns:<token>`.

- **FCM**: HTTP v1 com conta de serviço (assertion RS256; o token OAuth2 fica em cache no worker até cinco minutos antes de expirar).
- **APNs**: autenticação por token (JWT ES256 reaproveitado por 50 minutos) sobre HTTP/2.

Tokens que o provedor diz não existirem mais vão para `onInvalidToken` em vez de falhar a entrega.

### Banco

Grava na tabela `notifications` da migration `database/migrations/20261119.000000_0_create_notifications.php` do pacote (copie para o diretório de migrations do app). `DatabaseNotifications` lista, conta não lidas, marca como lida ou não lida, apaga e limpa as antigas, sempre limitado ao destinatário.

### Webhook

> Pacote `pushinbr/nimbus-notifications-webhook` (separado do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-notifications-webhook`. Namespaces e classes não mudaram.

Faz POST de `{"id","event","created_at","data"}` com os cabeçalhos `Nimbus-Event`, `Nimbus-Delivery` (o ID da notificação, para o receptor descartar duplicadas) e `Nimbus-Signature: t=<unix>,v1=<HMAC-SHA256 hex de "t.corpo">`. O receptor confere com:

```php
use Nimbus\Notifications\Webhook\WebhookSignature;

WebhookSignature::verify($header, $body, $secret);
```

O segredo nunca entra no payload do job; use `secretFor:` para segredos por URL.

`WebhookMessage::header('X-Tenant', 'acme')` acrescenta um cabeçalho. O nome não diferencia maiúsculas: os cabeçalhos do canal (`Content-Type`, `User-Agent`, `Nimbus-Event`, `Nimbus-Delivery`, `Nimbus-Signature`) e os do transporte (`Content-Length`, `Host`, `Transfer-Encoding`, `Connection`) sempre vencem, e um cabeçalho com um desses nomes, em qualquer caixa, fica fora da entrega. Desde a versão 0.8.2.

> **URL por destinatário:** quando o próprio usuário cadastra a URL do webhook (SaaS, multi-tenant), ela é entrada não confiável. Confira o esquema (`https`) e o host no cadastro, e não mostre ao usuário a exceção da entrega. A proteção abaixo vale mesmo sem essa validação.

#### Destinos internos (SSRF)

Desde a versão 0.8.1, o `WebhookChannel` só entrega em endereço público. Antes de cada entrega:

1. resolve o host uma vez (registros A e AAAA do DNS, mais o resolvedor do sistema, que lê o `/etc/hosts`);
2. recusa a entrega se **qualquer** endereço não for público: loopback, rede privada (RFC 1918, ULA), link-local (`169.254.169.254`, `fe80::/10`), CGNAT, `0.0.0.0`, multicast ou reservado. Também recusa o IPv4 mapeado em IPv6 (`::ffff:127.0.0.1`) e o NAT64 (`64:ff9b::/96`) de um endereço interno, e hosts que o curl leria como IPv4 (`127.1`, `0177.0.0.1`, `0x7f.1`);
3. conecta nos endereços conferidos. Com o `CurlHttpClient` (`CURLOPT_RESOLVE`), uma resposta de DNS diferente depois da checagem (DNS rebinding) não muda o destino.

A recusa é permanente (sem retry), com a mensagem `Webhook destination is not a public address.` Uma URL com usuário e senha, barra invertida ou host fora do padrão de nomes também é recusada, com `Webhook URL is invalid.`

Com o bloqueio ligado, o canal usa o `CurlHttpClient` quando o ext-curl está carregado, também dentro do PAM. O curl bloqueia o worker enquanto entrega (como o HTTP/2 do push), porque o cliente HTTP do PAM ainda não conecta num IP dado. Com outro `HttpClient` (o do PAM sem curl, ou PSR-18), o destino é conferido, mas o transporte resolve o host de novo, e sobra a janela de DNS rebinding. Com proxy HTTP no ambiente (`http_proxy`, `HTTPS_PROXY`), é o proxy que resolve o host.

Para entregar em serviço da rede interna, desligue o bloqueio. Isso **não é seguro** quando a URL vem de usuário:

```php
new WebhookChannel((string) getenv('WEBHOOK_SECRET'), allowPrivateNetworks: true);
```

Para trocar o DNS (resolvedor próprio, testes), passe `resolver:`, uma closure que recebe o host e devolve a lista de IPs.

As mensagens de falha não dizem o que aconteceu na rede, para não virarem um mapa da rede interna: `Webhook delivery failed.` vale para timeout, conexão recusada e DNS, e `Webhook endpoint rejected the delivery.` vale para qualquer status HTTP de erro. Para o log do app, a causa fica em `$e->getPrevious()` e o status em `$e->status` (`NotificationDeliveryException`).

### Cliente HTTP

Push e webhooks usam a interface `HttpClient`. `HttpClients::detect()` escolhe o cliente não bloqueante do PAM dentro do runtime e o ext-curl fora dele (e para HTTP/2, que o cliente do PAM não fala). `Psr18HttpClient` embrulha qualquer cliente PSR-18. O `HttpRequest::$resolve` lista os IPs em que o transporte deve conectar, em vez de resolver o host da URL. O `CurlHttpClient` aplica a lista só naquela requisição, e os outros clientes a ignoram.

## Testes

Registre `Notifier::fake()` onde se espera um `NotificationDispatcher`:

```php
use Nimbus\Notifications\NotificationDispatcher;
use Nimbus\Notifications\Notifier;

$notifications = Notifier::fake();
$app->container()->instance(NotificationDispatcher::class, $notifications);

// ... executa o código ...

$notifications->assertSentTo($user, InvoicePaid::class);
$notifications->assertSentLaterTo($user, InvoicePaid::class);
$notifications->assertNotSentTo($other, InvoicePaid::class);
$notifications->assertNothingSent();
```
