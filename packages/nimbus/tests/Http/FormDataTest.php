<?php

declare(strict_types=1);

namespace Nimbus\Tests\Http;

use Nimbus\Http\FormData;
use Nimbus\Http\RequestData;
use Nimbus\Tests\Fixtures\LoginRequest;
use Nimbus\Validation\Input;
use Pam\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * PAM's server streams a multipart/form-data body to disk and hands the request no raw body:
 * the fields are in $_POST (card push-in/pam-team#535). The test client keeps the raw body.
 */
final class FormDataTest extends TestCase
{
    /** @var array<array-key, mixed> */
    private array $post = [];

    protected function setUp(): void
    {
        $this->post = $_POST;
    }

    protected function tearDown(): void
    {
        $_POST = $this->post;
    }

    public function testStreamedMultipartFieldsComeFromTheRuntime(): void
    {
        $_POST = ['_token' => 'csrf-1', '_method' => 'PUT', 'email' => 'ana@example.test', 'tags' => ['a', 'b']];
        $request = $this->streamed('multipart/form-data; boundary=XQA');

        self::assertSame($_POST, FormData::parse($request));
        self::assertSame('csrf-1', FormData::field($request, '_token'));
        self::assertSame('PUT', FormData::field($request, '_method'));
        self::assertNull(FormData::field($request, 'tags'));
        self::assertSame('b', RequestData::input($request, 'tags.1'));
        // Without a boundary (PAM's transport accepts it too) the fields are the same.
        self::assertSame($_POST, FormData::parse($this->streamed('Multipart/Form-Data')));
    }

    public function testARawBodyNeverReadsTheRuntimeFields(): void
    {
        $_POST = ['_token' => 'from-another-context', 'admin' => '1'];
        $body = "--XQA\r\nContent-Disposition: form-data; name=\"_token\"\r\n\r\nfrom-the-body\r\n--XQA--\r\n";
        $request = new Request('POST', '/', [], ['content-type' => ['multipart/form-data; boundary=XQA']], $body);

        self::assertSame(['_token' => 'from-the-body'], FormData::parse($request));
    }

    public function testOtherEmptyBodiesStayEmpty(): void
    {
        $_POST = ['_token' => 'from-another-context'];

        foreach (['application/x-www-form-urlencoded', 'application/json', 'text/plain', ''] as $type) {
            $headers = $type === '' ? [] : ['content-type' => [$type]];
            self::assertSame([], FormData::parse(new Request('POST', '/', [], $headers, '')), $type);
        }
    }

    public function testFormRequestAndInputValidateStreamedMultipartFields(): void
    {
        $_POST = ['email' => 'ana@example.test'];
        $request = $this->streamed('multipart/form-data; boundary=XQA');

        self::assertSame(['email' => 'ana@example.test'], (new LoginRequest($request))->validated());
        self::assertSame('ana@example.test', (new FormDataContact($request))->email);
    }

    private function streamed(string $contentType): Request
    {
        return new Request('POST', '/', [], ['content-type' => [$contentType]], '');
    }
}

final class FormDataContact extends Input
{
    public string $email;
}
