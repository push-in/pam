# Autenticação

A autenticação gira em torno de um contrato: `Nimbus\Auth\Authenticator`, que recebe a requisição e devolve um `Principal` (`identifier()` e `can($ability)`) ou `null`. O app registra uma implementação no container, e `auth()` nas rotas passa a exigir um principal:

```php
use Nimbus\Auth\Authenticator;

$app->container()->instance(Authenticator::class, $authenticator);

$router->get('me', [MeController::class, 'show'])->auth();
$router->auth()->prefix('account')->group(function (RouteRegistrar $router): void { /* ... */ });
```

Sem principal, a resposta é `401` (`Unauthenticated`). Se alguma rota exige autenticação (`auth()`, `can()` ou um grupo autenticado) e nenhum `Authenticator` está no container quando o app começa a servir (`$app->listen()`, o que o `pam dev` e o `pam start` chamam), o app não sobe: um `LogicException` cita as rotas, em vez de cada requisição responder `500`. Registre o `Authenticator` antes, num provider (`register()` ou `boot()`) ou no bootstrap. Testes com `TestClient` não passam pelo `listen()` e podem ligar o `Authenticator` depois do `boot()`, como faz o `actingAs()`.

Com principal, `AuthenticateMiddleware` coloca no escopo da requisição o `Principal` e o `AuthContext`, que a action pode receber:

```php
use Nimbus\Auth\Principal;

public function show(Principal $user, Response $response): Response
{
    return $response->json(['id' => $user->identifier()]);
}
```

Implementações incluídas:

| Classe | Credencial |
| --- | --- |
| `BearerTokenAuthenticator` | token assinado (`HmacTokenCodec` ou outro `AccessTokenVerifier`) |
| `PersonalAccessTokenAuthenticator` | token pessoal gravado no banco |
| `JwtAuthenticator` | JWT (`JwtCodec`) |
| `SessionAuthenticator` | sessão web ([Sessão](./sessao.md)) |
| `ChainAuthenticator` | tenta várias em ordem |

## Tabelas

Tokens pessoais, refresh, tokens de uso único, revogações e estado OAuth usam as tabelas `personal_access_tokens`, `refresh_tokens`, `auth_tokens`, `revoked_tokens` e `oauth_states`. Publique a migration uma vez e rode as migrations:

```php
$migrations->publish('create_auth_tables', \Nimbus\Auth\AuthTablesMigration::class);
```

Todo token gravado é o SHA-256 de um segredo aleatório de 256 bits, comparado em tempo constante. O token em texto aparece só na resposta que o entrega.

Nos exemplos abaixo, `$databases` é o `ArcanoDatabaseProvider` registrado pelo provider do Arcano:

```php
use Nimbus\Database\ArcanoDatabaseProvider;

$databases = $app->container()->get(ArcanoDatabaseProvider::class);
```

## Token bearer assinado (HMAC)

`HmacTokenCodec` emite e valida tokens de acesso HS256 sem consultar o banco: tamanho limitado, assinatura, emissor e audiência comparados em tempo constante, `iat`/`nbf`/`exp`, ID único e abilities.

```php
use Nimbus\Auth\BearerTokenAuthenticator;
use Nimbus\Auth\HmacTokenCodec;

$tokens = new HmacTokenCodec(
    secret: $secretDoGerenciadorDeSegredos,   // mínimo de 32 bytes, fora do controle de versão
    issuer: 'https://auth.example.com',
    audience: 'orders-api',
);

$app->container()->instance(Authenticator::class, new BearerTokenAuthenticator($tokens));

$token = $tokens->issue('user:42', ['orders:read'], ttlSeconds: 900);
```

O token de acesso dura no máximo 24 horas; renove com refresh tokens em vez de emitir tokens longos. Para trocar a chave sem derrubar sessões, defina `keyIdentifier` na chave ativa e passe até quatro chaves antigas em `verificationKeys`. Um `kid` desconhecido é recusado antes de qualquer claim ser lido.

## Tokens pessoais com abilities

Tokens para CLI, integrações e apps, guardados no banco:

```php
use Nimbus\Auth\PersonalAccessTokenAuthenticator;
use Nimbus\Auth\PersonalAccessTokens;

$tokens = new PersonalAccessTokens($databases);
$app->container()->instance(Authenticator::class, new PersonalAccessTokenAuthenticator($tokens));

// numa action autenticada:
$new = $tokens->create('user:42', 'CLI', ['products:read', 'products:write']);
return $response->json($new->toArray(), 201);   // mostra o token em texto uma única vez
```

```php
$router->post('products', [ProductController::class, 'store'])->can('products:write');
```

- Formato: `nbp_{id}.{segredo}`.
- `create($subject, $name, $abilities, $expiresAt)`: `expiresAt` opcional (timestamp Unix).
- `last_used_at` é atualizado no máximo uma vez por minuto.
- `tokensFor($subject)` lista; `revoke($id)` e `revokeAll($subject)` revogam.
- Abilities aceitam `*` e curingas por namespace (`products:*`, `orders.*`).

## Access token e refresh token

`TokenPairIssuer` emite o par no formato de resposta OAuth 2 (`token_type`, `access_token`, `expires_in`, `refresh_token`, `scope`). O access token vem de um `HmacTokenCodec` ou `JwtCodec`; o refresh token fica no banco.

```php
use Nimbus\Auth\RefreshTokens;
use Nimbus\Auth\TokenPairIssuer;
use Nimbus\Security\Hash;

$pairs = new TokenPairIssuer($codec, new RefreshTokens($databases), accessTtlSeconds: 900);

// login: depois de conferir a senha
if ($user === null || !Hash::check($input->password, $user->password)) {
    throw new HttpException(401, ProblemCode::Unauthenticated, 'Invalid credentials.');
}
return $response->json($pairs->issue('user:' . $user->id, ['orders:read'])->toArray());
```

- `refresh($refreshToken)` gasta o refresh token e devolve um par novo da mesma família.
- Um refresh token já gasto que aparece de novo revoga a família inteira e responde `401` (detecção de reuso).
- `RefreshTokens::revokeAll($subject)` desloga o usuário de todos os dispositivos.
- Para revogar um access token sem estado antes de expirar, grave o `jti` (`TokenPrincipal::$tokenIdentifier`) num `TokenRevocationStore` compartilhado: `DatabaseTokenRevocationStore` ou `Nimbus\Redis\RedisTokenRevocationStore`, passado ao `BearerTokenAuthenticator` ou ao `JwtAuthenticator`. O `MemoryTokenRevocationStore` vale só para um worker. Um JWT sem `jti` (de um provedor de identidade, por exemplo) é identificado pelo hash do `header.payload` assinado, e assim continua revogado com qualquer codificação da assinatura.

`ChainAuthenticator` combina formas de autenticação, por exemplo access tokens primeiro e tokens pessoais depois:

```php
use Nimbus\Auth\ChainAuthenticator;

$app->container()->instance(Authenticator::class, new ChainAuthenticator(
    new BearerTokenAuthenticator($codec, $revocations),
    new PersonalAccessTokenAuthenticator(new PersonalAccessTokens($databases)),
));
```

## JWT

`JwtCodec` usa o `firebase/php-jwt`:

```bash
pam composer require firebase/php-jwt
```

```php
use Nimbus\Auth\JwtAuthenticator;
use Nimbus\Auth\JwtCodec;

$jwt = JwtCodec::hmac($secret, 'https://api.example.com', 'orders-api');                 // HS256/384/512
$jwt = JwtCodec::asymmetric($publicPem, $privatePem, $issuer, $audience, 'ES256');       // RS256, ES256, EdDSA
$jwt = JwtCodec::fromJwks($jwksDocument, 'https://idp.example.com', 'orders-api');       // só verifica

$app->container()->instance(Authenticator::class, new JwtAuthenticator($jwt, $revocations));
```

Cada chave fica presa ao seu algoritmo, e o token precisa ter `kid`, `iss`, `aud`, `sub` e `exp`. As abilities vêm na claim `scope` (os arrays `scp` e `abilities` também são aceitos). `JwtCodec::fromKeySet(new CachedKeySet(...))` verifica contra um JWKS remoto com cache via PSR-18/PSR-6.

## Login social (OAuth)

> Pacote `pushinbr/nimbus-socialite` (separado do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-socialite`. Namespaces e classes não mudaram.

`Nimbus\Auth\OAuth\SocialLogin` executa o fluxo authorization code de qualquer provider do `league/oauth2-client` para clientes de API. O estado e o verificador PKCE ficam no servidor.

```php
use League\OAuth2\Client\Provider\Github;
use League\OAuth2\Client\Provider\Google;
use Nimbus\Auth\OAuth\DatabaseOAuthStateStore;
use Nimbus\Auth\OAuth\OAuthHttpHandler;
use Nimbus\Auth\OAuth\SocialLogin;

$http = ['httpClient' => OAuthHttpHandler::client(['timeout' => 10])];
$social = new SocialLogin(
    ['google' => new Google([...], $http), 'github' => fn () => new Github([...], $http)],
    new DatabaseOAuthStateStore($databases),     // ou Nimbus\Redis\RedisOAuthStateStore
    $app->container()->get(SocialUsers::class),  // seu SocialUserResolver: veja "Vincular a identidade a uma conta"
    $pairs,                                      // qualquer LoginTokenIssuer
    abilities: ['*'],
);
```

- `GET /auth/oauth/{provider}` devolve `authorization_url` e `state`.
- `POST /auth/oauth/{provider}/callback` com `code` e `state` troca o código e devolve um token do Nimbus.
- As duas respostas saem com `Cache-Control: no-store`: nem o navegador, nem um proxy, nem o `ResponseCacheMiddleware` guardam o `state` ou o token.

O `league/oauth2-client` fala com o provider pelo Guzzle, que bloqueia o worker inteiro do PAM enquanto o provider responde à troca do código e ao pedido do perfil. Nesse tempo, todas as rotas daquele worker esperam. Com o `OAuthHttpHandler::client()` como `httpClient` do provider, as duas chamadas passam pelo cliente HTTP do PAM (o `PamTransport` do `Nimbus\Http\Client\Http`), que suspende só a requisição do login. Nos testes, quem responde é o `Http::fake()`. Fora do PAM, e quando o pedido precisa do que o cliente do PAM não tem (proxy, certificado de cliente, arquivo de CA no `verify`, resposta em stream ou comprimida, HTTP/2), o handler padrão do Guzzle continua mandando o pedido. Sem `timeout`, o pedido tem 30 segundos (o Guzzle sozinho esperaria para sempre). O teste `tests/nimbus/social-login-nonblocking.sh` mede isso num app real.

As rotas são registradas pelo `AuthRoutes`, abaixo. Com o `DatabaseOAuthStateStore`, agende `$states->prune()` diariamente: ele apaga os logins que começaram e não terminaram.

### Vincular a identidade a uma conta

> **Não encontre o usuário só pelo e-mail que o provider devolve.** Quem cria, num provider, uma conta com o e-mail de outra pessoa sem verificá-lo, ou usa um provider em que o dono do tenant define o e-mail (Entra ID, a classe "nOAuth"), entra na conta dessa pessoa.

O resolver abaixo é o de referência. Ele está testado em `packages/nimbus-socialite/tests/Fixtures/ReferenceSocialUsers.php`.
- Encontra a identidade pelo par `(provider, id)`, guardado numa tabela `social_identities` com chave única nesse par.
- Só junta a identidade a uma conta existente pelo e-mail quando três condições valem: o provider verificou o endereço (`$identity->emailVerified`), o provider é confiável para o domínio do endereço, e a conta também verificou esse endereço. Fora isso, responde 409, e a pessoa entra na conta e vincula o provider por lá.
- Uma conta nova só guarda o e-mail que o provider garante.
- `name` e `email` nunca servem para autorização.
- Crie o usuário e o vínculo na mesma transação: duas callbacks simultâneas da mesma identidade nova senão criam dois usuários, e a segunda falha na chave única.

```php
use Nimbus\Auth\AuthUserProvider;
use Nimbus\Auth\OAuth\SocialIdentity;
use Nimbus\Auth\OAuth\SocialUserResolver;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;

final readonly class SocialUsers implements SocialUserResolver
{
    /** @param array<string, list<string>> $emailAuthorities domínios que cada provider pode verificar ('*' = qualquer) */
    public function __construct(
        private AuthUserProvider $users,
        private SocialAccounts $accounts,            // a tabela social_identities e a criação de usuário
        private array $emailAuthorities = ['google' => ['*']],
    ) {
    }

    public function resolve(SocialIdentity $identity): string
    {
        $linked = $this->accounts->linkedUser($identity->provider, $identity->id);
        if ($linked !== null) {
            return $linked;
        }

        $email = $this->vouchedEmail($identity);
        $existing = $identity->email === null ? null : $this->users->findByEmail($identity->email);
        if ($existing !== null) {
            if ($email === null || !$existing->hasVerifiedEmail()) {
                throw new HttpException(409, ProblemCode::Conflict,
                    'An account already uses this e-mail address. Sign in to it and link the provider from there.');
            }
            $userId = $existing->authIdentifier();
        } else {
            $userId = $this->accounts->createUser($identity, $email);
        }
        $this->accounts->link($identity->provider, $identity->id, $userId);

        return $userId;
    }

    private function vouchedEmail(SocialIdentity $identity): ?string
    {
        $email = $identity->email;
        if ($email === null || !$identity->emailVerified) {
            return null;
        }
        $at = strrpos($email, '@');
        $domain = $at === false ? '' : strtolower(substr($email, $at + 1));
        $domains = $this->emailAuthorities[$identity->provider] ?? [];

        return $domain !== '' && (in_array('*', $domains, true) || in_array($domain, $domains, true)) ? $email : null;
    }
}
```

O `$identity->emailVerified` só vem `true` quando o provider manda `email_verified` ou `verified_email`. Por exemplo, o Google manda e o GitHub não. Inclua um provider em `$emailAuthorities` só para os domínios em que ele é a autoridade do endereço. No Entra ID, por exemplo, liste apenas os domínios do seu próprio tenant.

## Reset de senha e verificação de e-mail

Implemente `Nimbus\Auth\AuthUser` na entidade de usuário (`authIdentifier()`, `hasVerifiedEmail()` e as rotas de notificação, com o trait `RoutesNotifications`) e `Nimbus\Auth\AuthUserProvider` no repositório (`findById`, `findByEmail`, `updatePassword`, `markEmailAsVerified`). Depois registre as rotas:

```php
use Nimbus\Auth\AuthRoutes;
use Nimbus\Auth\EmailVerification;
use Nimbus\Auth\OneTimeTokens;
use Nimbus\Auth\PasswordResets;
use Nimbus\Auth\SessionRevocations;
use Nimbus\Redis\RedisRateLimitStore;

$oneTime = new OneTimeTokens($databases);
// Signs the user's web sessions out on reset; give it to the SessionAuthenticator too:
// new SessionAuthenticator($container, $resolver, $sessionRevocations)
$sessionRevocations = new SessionRevocations($oneTime);

(new AuthRoutes(
    passwords: new PasswordResets($users, $oneTime, $notifier, 'https://app.example.com/reset?token={token}',
        revoke: [$refreshTokens, $personalAccessTokens, $sessionRevocations]),
    verification: new EmailVerification($users, $oneTime, $notifier, 'https://app.example.com/verify?token={token}'),
    tokens: $pairs,
    social: $social,
    throttleStore: new RedisRateLimitStore($redis),
))->register($app, '/auth');
```

| Rota | Corpo | Resposta |
| --- | --- | --- |
| `POST /auth/password/forgot` | `email` | 202, igual para e-mail desconhecido |
| `POST /auth/password/reset` | `token`, `password` | 204 ou 422 |
| `POST /auth/email/verify` | `token` | 204 ou 422 |
| `POST /auth/email/resend` | autenticado | 202 |
| `POST /auth/token/refresh` | `refresh_token` | par de tokens ou 401 |
| `POST /auth/token/revoke` | `refresh_token` | 204 |

- O par de tokens do `POST /auth/token/refresh` sai com `Cache-Control: no-store` e `Pragma: no-cache` (RFC 6749, seção 5.1). Uma rota de login sua que devolve token deve mandar o mesmo header.
- Tokens de reset e verificação são de uso único, expiram (uma hora e um dia por padrão) e substituem o token anterior do usuário.
- O link sai pelas [Notificações](./notificacoes.md) com `send()`, nunca pela fila, para o token não entrar no payload de jobs. Passe `notification:` para personalizar o `MailMessage`.
- Cada usuário recebe no máximo um e-mail por minuto, e toda rota tem limite por cliente (abaixo).
- A senha nova é gravada com `Nimbus\Security\Hash`.

### Limite por cliente

As rotas do `AuthRoutes`, inclusive as de `social:` e de `extensions:`, dividem um limite por cliente: uma requisição por segundo, com rajada de `throttleBurst` (10). A chave vem de `ClientIpResolver::rateLimitKey()`:

- IPv4: o próprio endereço.
- IPv6: a rede /56 do endereço (`2001:db8:ab:cd00::/56`). Um único host costuma receber um /64 inteiro, e uma casa ou empresa pequena um /56 ou um /48; contar por endereço daria a um só cliente milhões de chaves.
- IPv4 escrito como IPv6 (`::ffff:192.0.2.1`, ou `64:ff9b::192.0.2.1` de um tradutor NAT64 ou SIIT) conta como o IPv4, sem agrupar.

O prefixo e os proxies confiáveis vêm do `ClientIpResolver` passado em `clientIp:`:

```php
use Nimbus\Http\ClientIpResolver;

(new AuthRoutes(
    passwords: $passwords,
    throttleStore: new RedisRateLimitStore($redis),
    clientIp: new ClientIpResolver(trustedProxies: ['10.0.0.0/8'], ipv6Prefix: 64),
))->register($app, '/auth');
```

- `ipv6Prefix` aceita de 32 a 128. Use 64 quando muitos usuários chegam por uma operadora móvel que dá um /64 a cada aparelho. Use 128 atrás de um tradutor NAT46 ou SIIT com prefixo próprio, em que cada endereço IPv6 é um cliente IPv4.
- `trustedProxies` só é necessário fora do PAM. No PAM, o `trustedProxies` do runtime já entrega o cliente em `REMOTE_ADDR`.
- Os stores padrão (a tabela compartilhada do PAM e, fora dele, a memória do processo) guardam até 65.536 buckets. Cheios, descartam primeiro os buckets ociosos e depois os usados há mais tempo, para um cliente novo sempre ter vaga. Quando precisam descartar buckets ainda em uso, registram um aviso no log, no máximo um por minuto: é sinal de que o store está pequeno para o tráfego. O `RedisRateLimitStore` não tem esse teto.

## Login web por sessão

Para apps com páginas, `SessionAuthenticator::login($user)` grava o usuário na sessão e regenera o ID da sessão; `logout()` invalida a sessão. O template `web` do `pam init` já traz login, cadastro, logout e reset de senha prontos. Veja [Sessão](./sessao.md).
