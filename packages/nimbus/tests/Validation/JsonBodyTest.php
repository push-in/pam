<?php

declare(strict_types=1);

namespace Nimbus\Tests\Validation;

use Nimbus\App;
use Nimbus\Auth\AuthInput;
use Nimbus\Testing\TestClient;
use Nimbus\Tests\Fixtures\LoginController;
use Nimbus\Tests\Support\TelemetryLog;
use Nimbus\Validation\FormRequest;
use Nimbus\Validation\Input;
use Nimbus\Validation\JsonBody;
use Nimbus\Validation\ValidationException;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A body that is not a JSON object is the client's error on every validation path: 422 with
 * `body`, and nothing logged as an unhandled exception.
 */
#[CoversClass(JsonBody::class)]
#[CoversClass(FormRequest::class)]
#[CoversClass(Input::class)]
#[CoversClass(AuthInput::class)]
final class JsonBodyTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function bodiesThatAreNotAnObject(): iterable
    {
        yield 'truncated object' => ['{"email":"dev@pamphp.com",'];
        yield 'not json' => ['not json'];
        yield 'invalid UTF-8' => ["{\"email\":\"\xff\"}"];
        yield 'deeper than 512' => [str_repeat('[', 600) . str_repeat(']', 600)];
        yield 'list' => ['[1,2]'];
        yield 'list of objects' => ['[{"email":"dev@pamphp.com"}]'];
        yield 'list after whitespace' => [" \r\n\t[1,2]"];
        yield 'string' => ['"dev@pamphp.com"'];
        yield 'number' => ['42'];
        yield 'null' => ['null'];
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function invalidBodiesWithEveryContentType(): iterable
    {
        foreach (self::bodiesThatAreNotAnObject() as $name => [$body]) {
            yield "{$name}, application/json" => [$body, 'application/json'];
            yield "{$name}, text/plain" => [$body, 'text/plain'];
            yield "{$name}, no content-type" => [$body, null];
        }
    }

    #[DataProvider('invalidBodiesWithEveryContentType')]
    public function testAFormRequestAnswers422WithoutLoggingAnError(string $body, ?string $type): void
    {
        $app = new App(discoverPackages: false);
        $app->post('/login', [LoginController::class, 'validated']);

        $this->assertRefusedWithoutAnErrorLog(new TestClient($app->boot()), '/login', $body, $type);
    }

    #[DataProvider('invalidBodiesWithEveryContentType')]
    public function testAnInputAnswers422WithoutLoggingAnError(string $body, ?string $type): void
    {
        $app = new App(discoverPackages: false);
        $app->post('/contacts', static fn (JsonBodyContact $input, Response $response): Response => $response->json(
            ['email' => $input->email],
            201,
        ));

        $this->assertRefusedWithoutAnErrorLog(new TestClient($app->boot()), '/contacts', $body, $type);
    }

    #[DataProvider('bodiesThatAreNotAnObject')]
    public function testTheAuthRoutesRefuseTheBodyAsAValidationError(string $body): void
    {
        try {
            AuthInput::string(new Request('POST', '/auth/password/forgot', [], ['content-type' => ['application/json']], $body), 'email');
            self::fail('The body was accepted.');
        } catch (ValidationException $error) {
            self::assertSame(['body' => [JsonBody::MESSAGE]], $error->errors);
        }
    }

    public function testObjectsAndFormsStillValidate(): void
    {
        $app = new App(discoverPackages: false);
        $app->post('/login', [LoginController::class, 'validated']);
        $app->post('/contacts', static fn (JsonBodyContact $input, Response $response): Response => $response->json(
            ['email' => $input->email],
            201,
        ));
        $client = new TestClient($app->boot());

        foreach (['/login' => 200, '/contacts' => 201] as $path => $status) {
            $client->postJson($path, ['email' => 'dev@pamphp.com'])->assertStatus($status)->assertJson(['email' => 'dev@pamphp.com']);
            $client->post($path, ['email' => 'dev@pamphp.com'])->assertStatus($status)->assertJson(['email' => 'dev@pamphp.com']);
            // `{}` and `[]` decode to the same empty array: an object without fields, not a list.
            foreach (['{}', '[]', ''] as $empty) {
                $client->request('POST', $path, headers: ['content-type' => 'application/json'], body: $empty)
                    ->assertStatus(422)
                    ->assertJsonValidationErrors('email')
                    ->assertJsonMissingValidationErrors('body');
            }
        }
    }

    public function testAnObjectWithNumericKeysIsAnObjectOnEveryPath(): void
    {
        // Associative decoding gives `["a", "b"]` for this body, the same as for `["a","b"]`.
        $body = ' {"0":"dev@pamphp.com","1":"b"}';
        $app = new App(discoverPackages: false);
        $app->post('/login', [LoginController::class, 'validated']);
        $app->post('/contacts', static fn (JsonBodyContact $input, Response $response): Response => $response->json(
            ['email' => $input->email],
            201,
        ));
        $client = new TestClient($app->boot());

        foreach (['/login', '/contacts'] as $path) {
            $client->request('POST', $path, headers: ['content-type' => 'application/json'], body: $body)
                ->assertStatus(422)
                ->assertJsonValidationErrors('email')
                ->assertJsonMissingValidationErrors('body');
        }

        try {
            AuthInput::string(new Request('POST', '/auth/password/forgot', [], ['content-type' => ['application/json']], $body), 'email');
            self::fail('The body was accepted.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('email', $error->errors);
            self::assertArrayNotHasKey('body', $error->errors);
        }
    }

    public function testTheFieldsOfAnObjectBodyWinOverTheQueryInAFormRequest(): void
    {
        $app = new App(discoverPackages: false);
        $app->post('/login', [LoginController::class, 'validated']);

        (new TestClient($app->boot()))
            ->json('POST', '/login?email=query@pamphp.com', ['email' => 'body@pamphp.com'])
            ->assertOk()
            ->assertJson(['email' => 'body@pamphp.com']);
    }

    private function assertRefusedWithoutAnErrorLog(TestClient $client, string $path, string $body, ?string $type): void
    {
        $logged = TelemetryLog::during(static function () use ($client, $path, $body, $type): void {
            $client->request('POST', $path, headers: $type === null ? [] : ['content-type' => $type], body: $body)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['body' => JsonBody::MESSAGE]);
        });

        $errors = array_filter($logged, static fn (array $entry): bool => $entry['level'] === 'error');
        self::assertSame([], array_values($errors));
    }
}

final class JsonBodyContact extends Input
{
    public string $email;
}
