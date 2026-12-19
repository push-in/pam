# Integridade do app (Play Integrity e App Attest)

> Pacote `pushinbr/nimbus-integrity` (Nimbus 0.8.16 ou mais novo): `pam composer require pushinbr/nimbus-integrity`. App Attest com `jewei/app-attest-php`; Play Integrity com uma chamada ao `decodeIntegrityToken` do Google pelo cliente HTTP do Nimbus, sem o SDK do Google.

O lado do app é o plugin [`pushinbr/pam-native-integrity`](https://github.com/push-in/pam-native-integrity): ele pede ao Android um token do Play Integrity e ao iOS uma atestação e asserções do App Attest. Nada disso prova coisa alguma até o servidor conferir. Este pacote faz essa conferência:

- **nonces de uso único** (`IntegrityNonces`), guardados onde todos os workers veem (tabela compartilhada do PAM ou cache compartilhado);
- **Play Integrity** (`PlayIntegrityVerifier`): o Google decifra o token, e o pacote confere pacote, `requestHash`, idade do token e os vereditos contra uma política;
- **App Attest** (`AppAttestVerifier`): atestação da chave uma vez, depois cada asserção com o contador (proteção contra replay);
- o middleware de rota **`integrity:<propósito>`**, que só deixa passar requisição com prova válida sobre o próprio corpo.

## Configuração

O `IntegrityServiceProvider` é descoberto pelo `composer.json` e registra no boot o que estiver configurado no `.env` e que o app não registrou antes:

```dotenv
# Android: o application ID e a chave JSON de uma conta de serviço do projeto Cloud vinculado no Play Console.
PLAY_INTEGRITY_PACKAGE=com.example.app
GOOGLE_APPLICATION_CREDENTIALS=/run/secrets/play-integrity.json
# iOS: TEAMID.bundle.id. Precisa do banco do app (ArcanoServiceProvider).
APP_ATTEST_APP_ID=ABCDE12345.com.example.app
# Opcionais: validade do nonce em segundos (padrão 300) e chaves de desenvolvimento do App Attest.
INTEGRITY_NONCE_TTL=300
APP_ATTEST_ENVIRONMENT=production
```

As chaves do App Attest ficam na tabela `app_attest_keys`. Publique a migration uma vez:

```php
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\Integrity\AppAttestKeysMigration;

$migrations = $app->container()->get(ArcanoMigrationManager::class);
$migrations->publish('create_app_attest_keys', AppAttestKeysMigration::class);
$migrations->migrate();
```

## Fluxo

1. O servidor emite um nonce para uma ação: `$nonces->issue('payment')`, numa rota com `->throttle(10, 1)` (ver Limites).
2. O app monta o corpo com o nonce dentro e gera a prova sobre esse corpo exato: no Android, `requestHash = base64(SHA-256(corpo))`; no iOS, uma asserção com `clientDataHash = SHA-256(corpo)`.
3. O app manda o corpo com `X-Integrity-Token` (Android) ou `X-App-Attest-Key-Id` e `X-App-Attest-Assertion` (iOS).
4. A rota com `->middleware('integrity:payment')` gasta o nonce e confere a prova. Só então o handler roda.

No iOS, antes do passo 4, o app atesta a chave uma vez por instalação: o servidor emite um nonce `attest`, o app chama `attestKey($keyId, hash('sha256', $nonce, true))`, e uma rota sua chama `$appAttest->attest($keyId, $atestacao, $nonce)` depois de `$nonces->consume($nonce, 'attest')`. O README do pacote tem as rotas completas, já com o limite de taxa.

Quando a ação protegida exige login, ponha a rota do nonce atrás dele também e prenda o nonce ao usuário: `$nonces->issue('payment', $auth->principal->identifier())` numa rota com `->auth()`. O `integrity:payment` depois de `->auth()` só gasta esse nonce para o mesmo principal, e o `throttle()` passa a contar por usuário em vez de por IP:

```php
use Nimbus\Auth\AuthContext;

$router->post('integrity/nonce', fn (Request $request, Response $response, IntegrityNonces $nonces, AuthContext $auth): Response
    => $response->json(['nonce' => $nonces->issue('payment', $auth->principal->identifier())]))->auth()->throttle(10, 1);

$router->post('payments', fn (Request $request, Response $response): Response
    => $response->json(['paid' => true]))->auth()->middleware('integrity:payment');
```

## O que é recusado

Toda recusa responde 401 sem dizer o motivo ao cliente. O motivo vai para o logger PSR-3 do app, com o propósito, o método e o caminho; nunca o token, a asserção, o nonce ou o corpo.

| Motivo | Quando |
| --- | --- |
| `missing_proof` | sem cabeçalho de prova, ou de uma plataforma sem verificador configurado |
| `invalid_nonce` | sem nonce no corpo, nonce desconhecido, vencido, de outro propósito ou já usado |
| `request_hash_mismatch` | token feito para outro corpo (o corpo mudou no caminho) |
| `package_mismatch`, `stale_token` | token de outro pacote; mais velho que 5 minutos ou do futuro |
| `app_not_recognized`, `device_integrity_failed` | app fora do `PLAY_RECOGNIZED` (build lateral, re-assinado); aparelho sem `MEETS_DEVICE_INTEGRITY` |
| `invalid_token`, `play_unavailable`, `google_auth_failed` | o Google recusou o token; o Google não respondeu ou deu erro; a conta de serviço não conseguiu token (falha fechada) |
| `unknown_key`, `invalid_signature`, `counter_not_increased` | chave não atestada; asserção sobre outro corpo; asserção repetida |
| `key_already_attested`, `nonce_mismatch`, `key_id_mismatch`, `environment_mismatch`, `category_not_allowed` | na atestação: chave já atestada (outra conta), desafio errado, keyId que não é o hash da chave, chave de desenvolvimento num servidor de produção, build do Xcode em produção |

## Política

O padrão do Play Integrity aceita `PLAY_RECOGNIZED` em aparelho com `MEETS_DEVICE_INTEGRITY` e não olha a licença. Para mudar, registre o seu verificador antes do boot:

```php
use Nimbus\Integrity\GoogleAccessTokens;
use Nimbus\Integrity\PlayIntegrityPolicy;
use Nimbus\Integrity\PlayIntegrityVerifier;
use Nimbus\Integrity\ServiceAccount;
use Nimbus\Http\Client\Http;

$http = Http::factory();
$app->container()->instance(PlayIntegrityVerifier::class, new PlayIntegrityVerifier(
    'com.example.app',
    new GoogleAccessTokens(ServiceAccount::fromFile('/run/secrets/play-integrity.json'), $http),
    $http,
    new PlayIntegrityPolicy(
        deviceLabels: ['MEETS_STRONG_INTEGRITY'],
        appLicensingVerdicts: ['LICENSED'],
        certificateSha256Digests: ['<SHA-256 em base64url do Play Console>'],
    ),
));
```

No App Attest, o padrão aceita chaves de produção de builds da App Store e do TestFlight (e aparelhos antes do iOS 27, que não informam como o app foi assinado). `APP_ATTEST_ENVIRONMENT=development` troca para chaves de desenvolvimento de builds do Xcode, nunca as duas ao mesmo tempo. Para outra política ou outro armazenamento, registre um `AppAttestVerifier` com o seu `AppAttest\Verifier` e o seu `AppAttestKeyStore`.

## Limites

- Onde ficam os nonces (`IntegrityServiceProvider::defaultNonceStore()`):
  1. no cache da aplicação, se o container tiver um `Repository` (ou se `Cache::useRepository()` tiver um que não seja o `MemoryStore` por worker);
  2. senão, sob o PAM, na tabela compartilhada `nimbus_integrity_nonces` (`SharedTableIntegrityNonceStore`, `INTEGRITY_NONCE_TABLE_ROWS` linhas, 65.536 no padrão). Todos os workers do `pam start` (um por CPU no padrão) a veem, e ela esvazia quando o servidor para;
  3. senão, num cache em memória por processo, com um aviso no log de erro em produção.
- Com mais de um servidor, registre um cache compartilhado antes do boot, e os nonces vão para ele: `$app->container()->instance(Repository::class, new Repository(new RedisCacheStore(RedisPool::fromEnvironment())));`. Num cache por worker ou por servidor, um nonce emitido num lugar é recusado (`invalid_nonce`) nos outros.
- Nonce custa ao servidor, por isso as rotas que emitem nonce têm `throttle()`. Sem limite, há dois efeitos:
  1. Uma tabela cheia de nonces ainda válidos recusa emitir outro (`issue()` lança exceção) em vez de descartar um que o cliente vai usar. Cerca de 220 requisições por segundo, de qualquer um, mantêm as 65.536 linhas cheias dentro dos 5 minutos de validade, e nenhum usuário consegue nonce. Num cache compartilhado, a mesma enxurrada faz a memória dele crescer.
  2. O `integrity:<propósito>` gasta o nonce e depois pede ao Google para decodificar o token. Com nonce de graça, qualquer um gasta a cota do Play Integrity, e depois disso toda requisição Android é recusada até a cota virar.
- O `throttle()` conta no cache da aplicação. Sem um cache compartilhado, cada worker do `pam start` tem a sua contagem, e o limite vale por IP (ou por usuário, atrás de `auth()`) vezes o número de workers. Atrás de proxy, configure o `PAM_TRUSTED_PROXIES` do PAM, senão todos os clientes dividem o endereço do proxy.
- Um nonce emitido com binding só é gasto pelo `integrity:<propósito>` para o principal cujo `identifier()` é o binding (a rota precisa de `auth()` antes). O `consume()` recebe o binding direto.
- Play Integrity: 10.000 decodificações por dia por projeto Cloud no padrão. O token de acesso da conta de serviço fica na memória do worker até perto de vencer (1 hora).
- O recibo do App Attest para a métrica de fraude da Apple não é conferido. Num aparelho que não informa como o app foi assinado, um app modificado consegue declarar a categoria e a versão do bundle da atestação: ali, a política de categoria é uma pista, não uma garantia.
