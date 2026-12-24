# Dois fatores e passkeys

> Pacote `pushinbr/nimbus-2fa` (Nimbus 0.8.1 ou mais novo): `pam composer require pushinbr/nimbus-2fa`. TOTP com spomky-labs/otphp; QR code opcional com `bacon/bacon-qr-code`; passkeys opcionais com `web-auth/webauthn-lib`. O pacote recusa as versões dessas bibliotecas com advisory de segurança publicada (`conflict` do Composer): `spomky-labs/otphp` a partir de 11.4.5 ou 11.5.2, `web-auth/webauthn-lib` a partir de 5.3.18 e `spomky-labs/cbor-php` a partir de 3.4.3 (3.3.5 na linha 3.3). Se o lock do app tem uma versão antiga, atualize antes: `pam composer update web-auth/webauthn-lib -W`.

O pacote cobre o segundo passo do login:

- **TOTP** (RFC 6238, os códigos de 6 dígitos de apps autenticadores), com confirmação antes de ativar;
- **códigos de recuperação** de uso único;
- **passkeys** (WebAuthn): cadastro e uso no login;
- **desafio no login**: quem tem segundo fator recebe um `challenge_token` no lugar dos tokens, e os tokens só saem depois do código ou da passkey.

## Tabelas

```php
use Nimbus\TwoFactor\TwoFactorLockCountMigration;
use Nimbus\TwoFactor\TwoFactorTablesMigration;
use Nimbus\TwoFactor\WebauthnCredentialKindMigration;

$migrations->publish('create_two_factor_tables', TwoFactorTablesMigration::class);
$migrations->publish('add_webauthn_credential_kind', WebauthnCredentialKindMigration::class);
$migrations->publish('add_two_factor_lock_count', TwoFactorLockCountMigration::class);
$migrations->migrate();
```

Cria `two_factor_credentials`, `two_factor_challenges` e `webauthn_credentials`. A segunda migration (0.8.5) acrescenta `webauthn_credentials.kind`: `passkey` ou `restore` (veja a seção "Chaves de restauração (Android)", abaixo). Quem vem da 0.8 publica só ela e roda `migrate()`: as linhas que já existem ficam `passkey` e continuam valendo. Ela é necessária para usar chaves de restauração e recomendada para o resto. Sem ela, as passkeys (login e segundo fator) funcionam como na 0.8.4. A terceira (0.8.8) acrescenta `two_factor_credentials.lock_count`, que faz cada bloqueio seguido durar mais (veja "Regras de segurança"). Quem vem da 0.8.7 publica só ela e roda `migrate()`. Sem ela, todo bloqueio dura 15 minutos, como na 0.8.7.

## Montagem

O `TwoFactorServiceProvider` (descoberto pelo `composer.json`) registra no boot, se o app não registrou antes:

- `TwoFactorStore` sobre o `ArcanoDatabaseProvider` do app;
- `TwoFactor`, quando `APP_KEY` existe (o segredo TOTP é cifrado com ela); o emissor mostrado no app autenticador é `APP_NAME`;
- `Passkeys`, quando `web-auth/webauthn-lib` está instalado e `WEBAUTHN_RP_ID` está definido (`WEBAUTHN_RP_NAME`, padrão `APP_NAME`; `WEBAUTHN_ORIGINS`, separadas por vírgula, padrão `https://{WEBAUTHN_RP_ID}`).

Esses serviços só existem depois do boot dos providers, e depois do `$app->boot()` o app não aceita mais rotas. Por isso a montagem roda num provider, e o pacote traz um pronto: o `TwoFactorAppProvider`. Registre-o no `bootstrap/app.php`, depois do `ArcanoServiceProvider` ([Primeiros passos](./primeiros-passos.md)) e do `$pairs`, o `TokenPairIssuer` do app ([Autenticação](./autenticacao.md#access-token-e-refresh-token)):

```php
// bootstrap/app.php
use Nimbus\TwoFactor\TwoFactorAppProvider;

$app->provider(new TwoFactorAppProvider($pairs));
```

No boot, ele:

- monta o `TwoFactorLogin` em volta do `$pairs` (com `Passkeys`, quando configuradas) e o registra no container;
- registra as rotas de `/auth/two-factor/...` (desafio do login, TOTP, códigos de recuperação, passkeys e step-up), com o mesmo throttle por cliente das rotas do `AuthRoutes`.

Opções: `path` (padrão `/auth`), `label` (o nome da conta no app autenticador, `fn (string $subject): string`) e `throttleStore`, `throttleBurst` e `clientIp`, iguais aos do `AuthRoutes` do app. Atrás de proxy, passe o mesmo `ClientIpResolver` com os proxies confiáveis. Sem `APP_KEY`, ou sem o banco, o boot falha com uma mensagem que diz o que falta.

A rota de login do app recebe o `TwoFactorLogin` como parâmetro e emite por ele, depois de conferir a senha:

```php
// routes.php
use Nimbus\TwoFactor\TwoFactorLogin;

$router->post('auth/login', function (Request $request, Response $response, TwoFactorLogin $login): Response {
    // ... encontra $user pelo e-mail enviado
    if ($user === null || !Hash::check($input->password, $user->password)) {
        throw new HttpException(401, ProblemCode::Unauthenticated, 'Invalid credentials.');
    }
    return $response->header('cache-control', 'no-store')
        ->json($login->issueLoginToken('user:' . $user->id, ['orders:read']));
});
```

A resposta leva um token (ou o `challenge_token`), então o `Cache-Control: no-store` a mantém fora do navegador, de proxies e do `ResponseCacheMiddleware`. As rotas `/two-factor/challenge`, `/two-factor/passkey/options` e `/two-factor/passkey` do pacote já respondem assim.

### Montagem própria

Para mudar a duração do desafio (`challengeSeconds`, padrão 300) ou o limite de tentativas (`maxAttempts`, padrão 5), ou para registrar as rotas de dois fatores no mesmo `AuthRoutes` das outras rotas de conta (`tokens:`, `social:`), escreva o provider do app e mova esse `AuthRoutes` para ele. A montagem vai no `boot()`, que roda depois do `TwoFactorServiceProvider`:

```php
// app/Providers/TwoFactorProvider.php
namespace App\Providers;

use Nimbus\App;
use Nimbus\Auth\AuthRoutes;
use Nimbus\Auth\TokenPairIssuer;
use Nimbus\TwoFactor\Passkeys;
use Nimbus\TwoFactor\TwoFactor;
use Nimbus\TwoFactor\TwoFactorLogin;
use Nimbus\TwoFactor\TwoFactorRoutes;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;

final class TwoFactorProvider implements ServiceProviderInterface
{
    public function __construct(private TokenPairIssuer $pairs)
    {
    }

    public function register(ApplicationInterface $app): void
    {
    }

    public function boot(ApplicationInterface $app): void
    {
        if (!$app instanceof App) {
            return;
        }
        $container = $app->container();
        $login = new TwoFactorLogin(
            $this->pairs,
            $container->get(TwoFactor::class),
            $container->has(Passkeys::class) ? $container->get(Passkeys::class) : null,
            challengeSeconds: 180,
        );
        $container->instance(TwoFactorLogin::class, $login);
        (new AuthRoutes(tokens: $this->pairs, extensions: [new TwoFactorRoutes($login)]))->register($app, '/auth');
    }
}
```

```php
// bootstrap/app.php
$app->provider(new App\Providers\TwoFactorProvider($pairs));
```

O mesmo código direto no `bootstrap/app.php` não funciona. Antes do boot, `$container->get(TwoFactor::class)` lança `Unable to resolve parameter $database`. Depois do `$app->boot()`, o `register()` das rotas lança `Pam application configuration is frozen`.

Quem não tem segundo fator recebe os tokens direto. Quem tem recebe:

```json
{"two_factor_required": true, "challenge_token": "9f…", "methods": ["totp", "recovery_code"], "expires_in": 300}
```

`SocialLogin` (pushinbr/nimbus-socialite) aceita o mesmo `$login` como `LoginTokenIssuer`, então o login social passa pelo mesmo desafio.

## Rotas

Todas sob `{caminho da conta}/two-factor` e com o throttle por cliente das rotas de conta ([Limite por cliente](./autenticacao.md#limite-por-cliente)).

| Rota | Autenticação | Corpo | Resposta |
| --- | --- | --- | --- |
| `POST /challenge` | não | `challenge_token`, `code` ou `recovery_code` | tokens; `422` código errado; `401` desafio inválido, vencido ou esgotado; `429` sujeito bloqueado, com `Retry-After` |
| `POST /passkey/options` | não | `challenge_token` | `token` e `options` para `navigator.credentials.get()` |
| `POST /passkey` | não | `challenge_token`, `passkey_token`, `credential` | tokens |
| `POST /totp` | sim | fator atual se já houver passkey | `201` com `secret`, `otpauth_uri` e `qr_svg` (com bacon/bacon-qr-code); `409` se já ativo; `403` sem fator atual |
| `POST /totp/confirm` | sim | `code` | `recovery_codes` (mostrados uma vez) |
| `POST /totp/disable` | sim | `code` | `204` |
| `POST /recovery-codes` | sim | `code` | novos `recovery_codes` |
| `GET /passkeys` | sim | — | lista (`id`, `name`, `created_at`, `last_used_at`, `backed_up`) |
| `POST /passkeys/options` | sim | fator atual se já houver um | `token` e `options` para `navigator.credentials.create()`; `403` sem fator atual |
| `POST /passkeys` | sim | `token`, `credential`, `name` | `201` com a passkey |
| `DELETE /passkeys/{id}` | sim | fator atual | `204`; `403` sem fator atual |
| `POST /step-up/options` | sim | `action` | `token` e `options` para `navigator.credentials.get()`; `404` sem passkey |
| `POST /step-up` | sim | `action`, `token`, `credential` | `step_up_token`, `action` e `expires_in` (300); `422` assinatura inválida |

### Trocar fatores pede um fator atual

Desde a 0.8.2, quem já tem um segundo fator precisa provar um fator atual para mudar os fatores: começar o TOTP (`POST /totp`, ação `totp.enroll`), cadastrar passkey (`POST /passkeys/options`, `passkey.add`) e remover passkey (`DELETE /passkeys/{id}`, `passkey.remove`). Sem isso, um token de acesso roubado bastaria para tirar o último fator ou cadastrar o fator de outra pessoa. O primeiro fator continua livre.

O corpo leva um destes campos:

- `code`: código TOTP atual;
- `recovery_code`: gasta um código de recuperação;
- `step_up_token`: confirmação com passkey. Peça `POST /step-up/options` com a `action`, assine com `navigator.credentials.get()` e mande o resultado a `POST /step-up`. O token vale para **uma** troca daquela ação, daquele sujeito, por 5 minutos (`TwoFactorRoutes::STEP_UP_SECONDS`).

Sem nenhum deles, a resposta é `403`; com código errado, `422`; com o sujeito bloqueado por códigos errados, `429` com `Retry-After` (segundos até o fim do bloqueio). O `DELETE` também leva corpo JSON:

```js
await fetch(`/auth/two-factor/passkeys/${id}`, {
    method: 'DELETE',
    headers: { 'content-type': 'application/json', authorization: `Bearer ${token}` },
    body: JSON.stringify({ step_up_token: stepUp.step_up_token }),
});
```

`(new TwoFactorRoutes($login))->allowFactorChangesWithoutCurrentFactor()` volta ao comportamento de antes. **É inseguro**: só para quem confere um fator atual por conta própria, num middleware dessas rotas.

`credential` é o `PublicKeyCredential` do navegador em JSON (`credential.toJSON()`), como objeto ou string. As `options` vêm no formato JSON do WebAuthn (campos binários em base64url): `PublicKeyCredential.parseCreationOptionsFromJSON()` e `parseRequestOptionsFromJSON()` convertem no navegador.

## Regras de segurança

- O segredo TOTP fica cifrado com `Nimbus\Security\Crypt` (chave `APP_KEY`, com rotação por `APP_PREVIOUS_KEYS`) e só vale depois de `confirm()` com um código correto.
- Cada código é aceito uma vez: o passo de tempo aceito fica gravado e a atualização é condicional (`totp_last_step < passo`), então dois workers não aceitam o mesmo código. Um código de passo anterior ao último aceito também é recusado.
- A comparação dos códigos é em tempo constante (`hash_equals`), com tolerância de um passo (30 s) para cada lado.
- Os códigos de recuperação têm 80 bits aleatórios (`XXXX-XXXX-XXXX-XXXX`); só o SHA-256 fica no banco, e o uso é compare-and-swap.
- Dez códigos errados seguidos (TOTP ou de recuperação) bloqueiam o sujeito em todos os workers (contador no banco). O primeiro bloqueio dura 15 minutos, e cada bloqueio seguido dura o dobro do anterior (30 minutos, 1 hora...), até 24 horas (`lockSeconds`, `maxLockSeconds`). Só um código certo encerra a série. Assim, quem tem a senha consegue conferir no máximo 70 códigos no primeiro dia e 10 por dia depois disso (cerca de 1% de chance em um ano, com a tolerância padrão de um passo), em vez de 960 por dia, todo dia. Durante o bloqueio, as passkeys continuam entrando.
- Um bloqueio quer dizer que alguém que tem a senha está chutando códigos. O callback `onLocked(string $subject, int $lockedUntil, int $lockCount)` do `TwoFactor` roda uma vez por bloqueio, depois de gravado, para o app avisar o dono (que deve trocar a senha). As exceções dele não são capturadas. O README do pacote mostra como registrar o seu `TwoFactor` com ele.
- Cada desafio de login aceita 5 tentativas e vence em 5 minutos. Cada tentativa é contada antes de o código ser conferido, então requisições simultâneas não conferem mais códigos do que esses limites.
- Um código certo zera o contador e encerra o bloqueio. Isso cobre a corrida em que o código certo usa a última tentativa enquanto um errado simultâneo, sem tentativa, bloqueia o sujeito: quem acabou de entrar não fica bloqueado. Durante um bloqueio nenhum código é conferido, então um código certo não o encerra antes da hora.
- Se outra requisição bloqueia o sujeito entre a checagem de bloqueio e a conferência do código, a resposta é `429`, como num bloqueio visto antes, e o desafio de login não perde a tentativa.
- O `challenge_token` e os tokens das cerimônias de passkey têm 256 bits e só o SHA-256 fica no banco; cada um é de uso único (quem apaga a linha é quem emite os tokens).
- Passkeys pedem atestação `none`, verificam origem (`WEBAUTHN_ORIGINS`), RP ID, assinatura e contador. Erros da biblioteca não vão para a resposta.

## Chaves de restauração (Android)

O Restore Credentials do Android (plugin `pushinbr/pam-native-credentials`) guarda uma credencial WebAuthn no backup do aparelho e entra sem toque num aparelho novo. Essa chave assina **sem verificação do usuário** e vai para a nuvem: ela não pode valer como passkey nem como segundo fator. Por isso ela tem o próprio tipo, `restore`, na mesma tabela:

```php
use Nimbus\TwoFactor\Passkeys;

// SHA-256 do certificado de assinatura do app, em base64url
$restoreKeys = Passkeys::forRestoreKeys($store, 'Acme', 'example.com', ['android:apk-key-hash:47DEQpj8HBSa-_TImW-5JCeuQeRkm5NMpJWZG3hSuFU']);

$options = $restoreKeys->registrationOptions('user:42', 'ada@example.com'); // depois do login
$restoreKeys->register('user:42', $options['token'], $credentialJson);

$options = $restoreKeys->authenticationOptions();                // no aparelho novo
$subject = $restoreKeys->authenticate($options['token'], $credentialJson); // ou null
```

- Cada instância de `Passkeys` só cadastra, lista, apaga e aceita credenciais do seu tipo. A chave de restauração não autentica nas passkeys do login nem completa um `TwoFactorLogin` (que recusa uma instância `restore`), e uma passkey não entra pela rota de restauração.
- `forRestoreKeys()` aceita só origens de app Android (`android:apk-key-hash:…`), nunca uma origem web, e pede `userVerification: discouraged`.
- Apague as chaves de restauração do usuário quando ele sair de todos os aparelhos, trocar a senha ou tiver a sessão revogada: um backup antigo não deve entrar depois. `$restoreKeys->deleteAll('user:42')` apaga todas as chaves de restauração do sujeito e devolve quantas eram; as passkeys dele ficam.
- Sem a migration `add_webauthn_credential_kind`, uma instância `restore` lança `\LogicException` em `registrationOptions()`, `register()`, `authenticationOptions()` e `authenticate()`, e nada é gravado: sem a coluna, uma chave de restauração passaria por passkey.
- `forRestoreKeys()` é um atalho: `new Passkeys(..., kind: Passkeys::KIND_RESTORE)` aplica as mesmas regras (só origem de app Android e sem verificação do usuário).

## Uso direto

```php
$enrollment = $twoFactor->enable('user:42', 'ada@example.com');
$enrollment->uri;      // otpauth://totp/Acme:ada%40example.com?secret=…&issuer=Acme
$enrollment->qrSvg();  // requer bacon/bacon-qr-code

$codes = $twoFactor->confirm('user:42', $code);   // lista de códigos de recuperação, ou null
$twoFactor->verify('user:42', $code);
$twoFactor->useRecoveryCode('user:42', 'ABCD-EFGH-JKLM-NPQR');
$twoFactor->check('user:42', $code);            // CodeCheck::Accepted, Rejected ou Locked (não conferido)
$twoFactor->assertNotLocked('user:42');          // TwoFactorLockedException (429, retryAfter) se bloqueado
$twoFactor->disable('user:42');
```

Desafios vencidos ficam na tabela até `pam bin/nimbus two-factor:prune` (agende diariamente).
