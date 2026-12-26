# Auditoria

> Pacote `pushinbr/nimbus-audit` (Nimbus 0.8.1 ou mais novo): `pam composer require pushinbr/nimbus-audit`. Referência de desenho: spatie/laravel-activitylog e owen-it/laravel-auditing.

`Nimbus\Audit\AuditLog` grava um log de atividade na tabela `activity_log`: as alterações das entidades marcadas com o trait `Auditable` e as entradas manuais do app. Cada entrada tem o log (`default`, `billing`…), o evento, a descrição, o sujeito (tipo e id), o causador (identificador do principal autenticado), as propriedades em JSON e, se ligado, IP e user agent.

## Tabela

```php
use Nimbus\Audit\AuditTablesMigration;

$migrations->publish('create_activity_log', AuditTablesMigration::class);
$migrations->migrate();
```

## Montagem

O `AuditServiceProvider` (descoberto pelo `composer.json`) registra no boot, se o app usa o `ArcanoServiceProvider`, um `AuditLog` sobre as conexões do Arcano, o torna o padrão de `activity()` e registra o `AuditObserver` com `ArcanoManager::observe()`. Sem Arcano ele não faz nada.

IP e user agent ficam desligados por padrão. Para ligar, registre a instância antes do boot:

```php
use Nimbus\Audit\AuditLog;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Http\ClientIpResolver;

$container = $app->container();
$container->instance(AuditLog::class, new AuditLog(
    $container->get(ArcanoDatabaseProvider::class),
    $container,
    $container->get(ArcanoManager::class),
    recordIpAddress: true,
    recordUserAgent: true,
    clientIp: new ClientIpResolver(['10.0.0.0/8']),   // proxies confiáveis
));
```

## Entidades auditadas

```php
use Nimbus\Audit\Auditable;

#[Entity(role: 'invoice', table: 'invoices')]
class Invoice
{
    use Auditable;

    public function auditExclude(): array
    {
        return ['internal_notes'];      // nunca gravados
    }

    public function auditMask(): array
    {
        return ['customer_email'];      // gravados como "***"
    }
}
```

Para cada `persist()`/`delete()` que passa por `ArcanoManager::entityManager()` (e por `firstOrCreate()`, `createOrFirst()` e `updateOrCreate()`), depois de um `run()` bem-sucedido:

| Evento | `properties` |
| --- | --- |
| `created` | `attributes`: os campos gravados |
| `updated` | `old` e `attributes`: só os campos que mudaram; sem mudança, nenhuma entrada |
| `deleted` | `old`: os campos antes de apagar |

As entradas usam os nomes das propriedades da entidade (`customerEmail`). As listas de `auditExclude()` e `auditMask()` aceitam o nome da coluna, como no exemplo, ou o da propriedade: `customer_email` e `customerEmail` pegam o mesmo campo de `#[Column(name: 'customer_email')] public string $customerEmail`. Sem o schema do Arcano, a coluna é o snake_case da propriedade.

Os nomes de `Nimbus\Database\EntityFields::SECRETS` (`password`, `password_hash`, `remember_token`, `api_token`, `token_hash`, `secret`, `two_factor_secret`, `two_factor_recovery_codes`, `totp_secret` e `recovery_codes`, o mesmo piso do painel admin) nunca são gravados, diga a entidade o que disser: o filtro compara o nome da propriedade e o da coluna sem `_` e sem diferença de maiúsculas, então `passwordHash`, `apiToken` e `twoFactorSecret` também ficam de fora. `totp_secret` e `recovery_codes`, as colunas do nimbus-2fa, entraram no piso na 0.8.2. Entidades alcançadas só por cascata (relações) não geram entrada; persista-as explicitamente se precisar delas no log.

Outros campos cuja propriedade ou coluna contém `password`, `passwd`, `pwd`, `secret`, `token`, `apikey`, `privatekey`, `credential`, `authorization`, `cookie`, `session`, `jwt`, `csrf`, `xsrf`, `dsn`, `signingkey`, `encryptionkey`, `hmackey`, `accesskey`, `recoverycode`, `passcode`, `pincode`, `pinhash`, `verificationcode`, `resetcode`, `onetimecode`, `twofactorcode`, `smscode`, `privkey`, `mnemonic` ou `seedphrase` (comparados em minúsculas, sem `_` e sem `-`: `passwordResetToken`, `password_history`, `accessToken`, `client_secret`, `smtpPassword`, `apiKey`, `pinHash`, `emailVerificationCode`), que têm a palavra `otp` (`otpHash`, `sms_otp`; só a palavra inteira, para não pegar `footprint`) ou que terminam na palavra `pin` (`walletPin`; não `pinColor`), são gravados como `***`, como os de `auditMask()`. A entrada continua dizendo que o campo mudou, mas sem o valor. Só ficam como estão `null`, número, booleano, data (`\DateTimeInterface`) e enum: `passwordChangedAt` segue útil na trilha. A exceção são os nomes de código (`EntityFields::isSecretCodeName()`: as últimas palavras do nome formam `otp`, `pin`, `otpcode`, `pincode`, `passcode`, `smscode`, `verificationcode`, `resetcode`, `onetimecode`, `twofactorcode` ou `recoverycode`, como em `otpCode`, `smsOtp`, `walletPin` e `email_verification_code`). Neles, um número é o próprio código e também vira `***`; um contador como `otpAttempts` continua como está. Qualquer outro valor é mascarado: texto, lista e também objeto, como um `Stringable` ou `JsonSerializable` que guarde um token. O critério é o tipo do valor, então a entidade não precisa declarar nada. Os nomes do piso acima (`password`, `password_hash`…) continuam fora da entrada. A comparação é por trecho do nome, de propósito: `tokenizer` e `secretary` também casam, e um texto neles vira `***`. Mascarar um campo inocente esconde só o valor; deixar passar um segredo o deixa legível no log para sempre. A lista está em `Nimbus\Database\EntityFields::SECRET_NAME_PARTS` (igual a `AuditLog::SECRET_NAME_PARTS`), e o painel do nimbus-admin esconde pelos mesmos nomes (`EntityFields::isSecretName()`).

Dentro de um valor gravado como JSON (array ou coluna `json`, `JsonSerializable`, texto JSON), as chaves com esses nomes também viram `***`, em qualquer nível: `settings` com `{"smtp":{"host":"…","password":"…"}}` fica `{"smtp":{"host":"…","password":"***"}}`. Valem as mesmas exceções (número, booleano, `null` e data RFC 3339 ficam), e um JSON sem nenhuma dessas chaves fica com o texto exato. Aninhamento além de 32 níveis é mascarado inteiro.

Até a 0.8.2, os valores dos campos `password*` eram gravados; até a 0.8.3, os dos outros nomes desta lista e as chaves dentro de JSON. Uma senha numérica (`{"password":12345678}`) e uma senha dentro de uma URL num campo de outro nome (`smtp://user:senha@host`) não são reconhecidas: declare esses campos em `auditMask()`. Depois de atualizar, rode o `audit:scrub` para mascará-los no que já está no log. Até a 0.8.7, os nomes de PIN, código de uso único e chave de carteira desta lista (`passcode`, `pinHash`, `otpCode`, `verificationCode`, `seedPhrase`…) e os códigos numéricos eram gravados em claro: depois de atualizar, rode o `audit:scrub` também.

Até a 0.8.0, com propriedades camelCase, esses segredos e os campos pedidos pela coluna em `auditExclude()`/`auditMask()` eram gravados. Depois de atualizar para a 0.8.1, rode `pam bin/nimbus audit:scrub` (seção "Retenção e limpeza", abaixo) e troque os tokens e segredos que possam ter ficado no `activity_log`.

Quem prefere herança pode estender `Nimbus\Audit\AuditedEntity`, que só usa o trait.

## Transações e falhas

A entrada é gravada na mesma conexão da requisição, dentro da transação do app quando há uma: se o app faz rollback, a entrada some junto. Cada gravação roda numa transação própria, que vira savepoint dentro da do app, então uma gravação que falha não deixa a transação do app inutilizável (no Postgres um erro sem savepoint aborta a transação inteira). A falha vai para o log de erros com a classe da entidade e da exceção, sem valores, e não chega ao app; `new AuditObserver($log, failOnError: true)` faz a exceção subir.

## Estado por requisição

O causador, o IP e o user agent são lidos do escopo da requisição do container a cada gravação (`AuthContext` e `Request`). O `AuditLog` não guarda nada de uma requisição, então uma instância serve todas as requisições de um worker sem misturar causadores.

## Entradas manuais

```php
use function Nimbus\Audit\activity;

activity('billing')
    ->performedOn($invoice)                // ou performedOn('invoice', 42)
    ->withProperties(['total' => 1990])
    ->event('sent')
    ->log('Invoice sent');

activity()->causedBy('system:nightly')->log('Reconciliation finished');
```

As propriedades seguem a regra de segredos das entidades: o valor de uma chave cujo nome contém um dos trechos da lista em "Entidades auditadas" (`password`, `token`, `secret`, `apiKey`…) é gravado como `***`, em qualquer nível. Valem as mesmas exceções: `null`, número, booleano e data (`\DateTimeInterface` ou texto RFC 3339) ficam como estão, menos o número numa chave com nome de código (`{"otp":123456}`); texto, array, lista e objeto viram `***`. Objetos entram como o `json_encode()` os escreve, então um `JsonSerializable` com um `token` também é mascarado, e um texto JSON em qualquer chave (o corpo de uma requisição) tem as chaves com nome de segredo mascaradas. Assim, `withProperties(['input' => $request->json()])` não guarda a senha nova nem um token de reset. Propriedades sem nenhum segredo são gravadas exatamente como antes. Para gravar de propósito um valor numa chave dessas, use outro nome. Até a 0.8.6, as propriedades de entradas manuais eram gravadas sem máscara: depois de atualizar, rode o `audit:scrub`.

## Consultas

Como no `Permissions`, o `AuditLog` entra no container no boot. Numa rota, receba-o como parâmetro (`AuditLog $audit`). Fora dela, use-o depois do `$app->boot()`, nunca no `bootstrap/app.php`.

```php
$audit = $app->container()->get(AuditLog::class);

$audit->forSubject($invoice);            // ou forSubject('invoice', 42)
$audit->causedBy('user:42', limit: 100);
$audit->inLog('billing');

$entry->old();          // valores antes
$entry->attributes();   // valores depois
```

Os resultados vêm do mais novo para o mais antigo, até 1.000 por chamada.

## Retenção e limpeza

```bash
pam bin/nimbus audit:prune --days=365            # apaga o que tem mais de 365 dias
pam bin/nimbus audit:prune --days=30 --log=debug
```

Agende o `audit:prune` no `Schedule` do app para rodar diariamente.

```bash
pam bin/nimbus audit:scrub --dry-run             # conta as entradas que mudariam, sem gravar
pam bin/nimbus audit:scrub                       # aplica as regras atuais às entradas já gravadas
```

O `audit:scrub` passa pelo `old` e pelo `attributes` de cada mudança de entidade: tira os segredos e os campos excluídos pela entidade e troca por `***` os mascarados, os valores dos campos com nome de segredo e as chaves com nome de segredo dentro de JSON, com as mesmas regras da gravação. No log, enum e data já são texto, então o scrub decide pelo tipo declarado da propriedade da entidade: fica como está só a propriedade cujo tipo aceita apenas `null`, número, booleano, data ou enum (`?Strength`, `?\DateTimeImmutable`, `?int`). Um tipo que aceita texto, lista ou outra classe (`?Token` que implementa `Stringable`, `int|Token`) é mascarado. Sem tipo declarado, só uma data gravada (texto RFC 3339, como `2026-12-10T05:00:00.000+00:00`) fica. Nas entradas manuais (as que não são mudança de entidade), o scrub aplica às propriedades a regra da gravação descrita em "Entradas manuais". Rodar de novo não muda nada.
