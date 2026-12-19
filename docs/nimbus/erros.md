# Erros: problem+json e `ProblemCode`

Erros de rota, `HttpException` e exceções não tratadas usam o mesmo formato Problem Details (RFC 9457), com `content-type: application/problem+json`:

```json
{"type":"https://pamphp.com/problems/conflict/","title":"Version conflict.","status":409,"code":5}
```

- `title` é a mensagem da exceção.
- `code` é o número estável do `ProblemCode`; `type` é a página do código em `https://pamphp.com/problems/<slug>/` (`ProblemCode::TYPE_BASE`, `$code->slug()` e `$code->type()`). O 429 do `RateLimitMiddleware` sai no mesmo formato.
- Campos extras (`details`) entram no corpo, mas não substituem `type`, `title`, `status` nem `code`.
- A mensagem de uma exceção inesperada vai para o log e nunca para o cliente; ele recebe `500` com `InternalError`.

## Lançar um erro

```php
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;

throw new HttpException(404, ProblemCode::NotFound, 'Product not found.');

throw new HttpException(409, ProblemCode::Conflict, 'Version conflict.', ['current_version' => 7]);
```

Assinatura: `new HttpException(int $status, ProblemCode $problemCode, string $message, array $details = [], ?Throwable $previous = null)`.

## Códigos

`Nimbus\Http\ProblemCode` é um enum com valores inteiros sequenciais. Clientes devem decidir pelo `code`, não pelo texto.

| Código | Caso | `slug` do `type` | Uso típico |
| ---: | --- | --- | --- |
| 1 | `ValidationFailed` | `validation-failed` | 422, validação ([Input](./validacao.md)) |
| 2 | `Unauthenticated` | `unauthenticated` | 401 |
| 3 | `Forbidden` | `forbidden` | 403 |
| 4 | `NotFound` | `not-found` | 404, inclusive rota inexistente |
| 5 | `Conflict` | `conflict` | 409 |
| 6 | `RateLimited` | `rate-limited` | 429 |
| 7 | `Timeout` | `timeout` | 504, prazo da requisição estourado (`DeadlineMiddleware`) |
| 8 | `InternalError` | `internal-error` | 500 |
| 9 | `MethodNotAllowed` | `method-not-allowed` | 405, com cabeçalho `Allow` |
| 10 | `InvalidSignature` | `invalid-signature` | 403, URL assinada inválida ou expirada |
| 11 | `PayloadTooLarge` | `payload-too-large` | 413 |
| 12 | `UnsupportedMediaType` | `unsupported-media-type` | 415 |
| 13 | `CsrfTokenMismatch` | `csrf-token-mismatch` | 419, token CSRF ausente ou errado |
| 14 | `ServiceUnavailable` | `service-unavailable` | 503 (ou o `--status` do `down`), aplicação em [manutenção](./manutencao.md) |

Até a 0.8.6, o `type` terminava em `/problems/<código>`, num domínio que nunca foi do projeto e não resolve. Quem compara o `type` como texto deve trocar para o novo valor, ou passar a comparar o `code` (veja o UPGRADE do pacote).

## Validação

`ValidationException` é uma `HttpException` com status `422`, código `1` e o membro `errors`:

```json
{
  "errors": {"email": ["The email field must be a valid email address."]},
  "type": "https://pamphp.com/problems/validation-failed/",
  "title": "The submitted data is invalid.",
  "status": 422,
  "code": 1
}
```

Em apps web com sessão, uma `ValidationException` numa requisição HTML vira redirect de volta com os erros e o input antigo na sessão (veja [Sessão](./sessao.md)).

## Formato do Laravel

Clientes escritos contra uma API Laravel esperam `{"message": "..."}`. `renderErrorsWith()` troca o formato de todos os erros HTTP, incluindo o 404 e o 405 do roteador, o 422 de validação, o 429 do `throttle` e o 500 de exceções sem `onError()`:

```php
use Nimbus\Http\JsonEncoding;
use Nimbus\Http\LaravelErrorRenderer;

$app->renderErrorsWith(new LaravelErrorRenderer());
$app->jsonEncoding(JsonEncoding::LARAVEL); // mesmos bytes do JsonResponse: unicode e / escapados
```

```json
{"message": "Not Found"}
{"message": "The name field is required. (and 1 more error)", "errors": {"name": ["The name field is required."], "email": ["The email field must be a valid email address."]}}
{"message": "Server Error"}
```

O problem+json continua o padrão (`ProblemDetailsRenderer`). Um formato próprio implementa `Nimbus\Http\ErrorRenderer::render(HttpException $error, Request $request, Response $response): Response`; o renderer atual fica no container como `ErrorRenderer::class`.

## Tratador próprio

`$app->onError()` substitui o tratamento das exceções que não são `HttpException`. Veja [Controllers](./controllers.md#tratamento-de-erros).
