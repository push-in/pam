<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** APP_LOCALE picks the language of a visitor who did not choose one. */
final class LocaleTest extends TestCase
{
    private string|false $locale = false;

    protected function setUp(): void
    {
        $this->locale = getenv('APP_LOCALE');
        putenv('APP_LOCALE=pt_BR');
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv($this->locale === false ? 'APP_LOCALE' : 'APP_LOCALE='.$this->locale);
    }

    public function test_app_locale_sets_the_default_language(): void
    {
        $this->get('/login')->assertOk()->assertSee('<title>Entrar · Nimbus', false);
        $this->get('/login?lang=en')->assertOk()->assertSee('<title>Sign in · Nimbus', false);
    }
}
