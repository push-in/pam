# OpenAPI e clientes gerados

> Pacote `pushinbr/nimbus-openapi` (separado do núcleo desde o Nimbus 0.8): `pam composer require pushinbr/nimbus-openapi`. Namespaces e classes não mudaram.

O Nimbus gera o documento OpenAPI 3 a partir das rotas registradas. Metadados opcionais em cada rota descrevem entrada e saída:

```php
$router->post('users', [UserController::class, 'store'])
    ->name('users.store')
    ->summary('Create a user')
    ->tags(['Users'])
    ->input(StoreUserRequest::class)     // um Input: vira o requestBody pelo Input::schema()
    ->output(UserResource::class);       // o JsonResource da resposta
```

## O que o documento descreve

Os geradores tipados da comunidade (`openapi-typescript`, `openapi-generator`, `swift-openapi-generator`) leem o `/docs/openapi.json`. Por isso, o documento segue o que as rotas fazem de fato:

- **Parâmetros de path:** um `->where()` com `RouteConstraint` vira o schema do parâmetro. `Integer` é `{"type": "integer", "minimum": 0}`, `Uuid` é `string` com `format: uuid`, e `Ulid`, `Slug`, `Alpha` e `AlphaNumeric` são `string` com o `pattern` da constraint. Sem constraint, ou com uma expressão própria, o parâmetro é `string`.
- **Resposta de um `JsonResource`:** o 200 vem no envelope que o `JsonResource` escreve, `{"data": …}`. O `toArray()` de um resource é código, e o gerador não sabe o que ele devolve. Para tipar o `data`, declare o schema no próprio resource:

  ```php
  final readonly class OrderResource extends JsonResource
  {
      public static function openApiSchema(): array
      {
          return [
              'type' => 'object',
              'required' => ['id', 'customer'],
              'properties' => ['id' => ['type' => 'integer'], 'customer' => ['type' => 'string']],
          ];
      }

      public function toArray(Request $request): array { /* ... */ }
  }
  ```

  Sem `openApiSchema()`, o `data` é `{"type": "object"}`, com a classe em `x-pam-class`, e o cliente gerado não tem os campos. Um `output()` que não é `JsonResource` é documentado sem envelope.
- **Erros:** toda operação documenta o `500`, e só uma operação com `Input` (ou `FormRequest`) documenta o `422`. Os dois têm corpo `application/problem+json`: `components.schemas.ProblemDetails` (RFC 9457, com `type`, `title`, `status` e o `code` inteiro do Nimbus), e o 422 acrescenta `errors` (`ValidationProblemDetails`). É o formato do `ProblemDetailsRenderer`, o padrão. Um app que troca o renderer (o `LaravelErrorRenderer`, por exemplo) responde em outro formato.

## Servir a documentação: `OpenApiDocs`

```php
use Nimbus\OpenApi\OpenApiDocs;

OpenApiDocs::register($app);                                    // GET /docs e GET /docs/openapi.json
OpenApiDocs::register($app, '/api/docs', 'Loja API', '2.1.0');  // caminho, título e versão
OpenApiDocs::register($app, assetUrl: '/assets/scalar/standalone.js'); // a Scalar servida pelo próprio app
```

`/docs/openapi.json` devolve o documento, gerado na primeira requisição e mantido enquanto o worker viver. As duas rotas do `OpenApiDocs` não entram nele.

`/docs` é uma página HTML com a referência interativa da Scalar, numa versão exata (`OpenApiDocs::SCALAR_VERSION`) do CDN jsDelivr e com `integrity` (SRI): se o arquivo mudar, o navegador não o executa. A resposta traz uma `Content-Security-Policy` que só permite esse script: nada inline, conexões só com a própria origem e nenhuma moldura (`frame-ancestors 'none'`).

Para não depender do CDN, sirva pelo app o `dist/browser/standalone.js` do pacote npm `@scalar/api-reference` e passe o caminho em `assetUrl` (a política passa a permitir `'self'`). Uma URL `https://` de outro host exige o `assetIntegrity` (`sha384-…`) do arquivo.

A página roda na origem do app. Em produção, proteja ou omita essas rotas se a API não for pública. Num app com sessão por cookie (o template `web`, o `/admin`), prefira servir a documentação só em desenvolvimento ou numa origem separada.

## Gerar o documento e clientes

```php
use Nimbus\OpenApi\ClientLanguage;
use Nimbus\OpenApi\OpenApiGenerator;

$contract = OpenApiGenerator::forApp($app, 'Loja API', '1.0.0');

$array = $contract->generate();
file_put_contents('openapi.json', $contract->toJson());

$typescript = $contract->client(ClientLanguage::TypeScript);
$kotlin = $contract->client(ClientLanguage::Kotlin);
$swift = $contract->client(ClientLanguage::Swift);
```

## Detectar mudanças incompatíveis

`CompatibilityChecker` compara dois documentos e lista remoções de caminhos e operações, cada uma com um `CompatibilityChangeCode` inteiro e estável. Rode no CI contra o documento da última versão publicada:

```php
use Nimbus\OpenApi\CompatibilityChecker;

$previous = json_decode(file_get_contents('openapi.released.json'), true, flags: JSON_THROW_ON_ERROR);
$changes = (new CompatibilityChecker())->breakingChanges($previous, OpenApiGenerator::forApp($app)->generate());

if ($changes !== []) {
    exit(1);
}
```
