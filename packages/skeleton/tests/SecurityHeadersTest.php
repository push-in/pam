<?php

declare(strict_types=1);

use Nimbus\App;
use Nimbus\Middleware\SecurityHeadersMiddleware;
use Nimbus\Testing\TestCase;

/** The application as bootstrap/app.php builds it, with its middleware. */
final class SecurityHeadersTest extends TestCase
{
    private const ENVIRONMENT = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'];

    /** @var array<string, string|false> */
    private array $previous = [];

    protected function createApplication(): App
    {
        foreach (self::ENVIRONMENT as $name => $value) {
            $this->previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }

        return require dirname(__DIR__) . '/bootstrap/app.php';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->previous as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    public function testResponsesSendTheStrictContentSecurityPolicy(): void
    {
        $this->getJson('/api/ping')
            ->assertOk()
            ->assertHeader('content-security-policy', SecurityHeadersMiddleware::DEFAULT_CSP)
            ->assertHeader('x-content-type-options', 'nosniff');
    }
}
